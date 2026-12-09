<?php

declare(strict_types=1);

namespace Sentry\DataCollection;

use Psr\Http\Message\StreamInterface;
use Sentry\SentrySdk;

/**
 * Reads a PSR-7 body and restores it's original position after reading finished.
 * It will only read body streams that are seekable, otherwise it could consume the body
 * for the application itself.
 */
final class Psr7BodyReader
{
    private function __construct()
    {
    }

    public static function read(StreamInterface $stream, int $limit): ?string
    {
        if ($limit <= 0) {
            return null;
        }

        if (!$stream->isReadable() || !$stream->isSeekable()) {
            return null;
        }

        $cancellation = null;
        $body = '';

        try {
            $position = $stream->tell();
            try {
                $stream->rewind();
                $readLimit = $limit + 1;

                while (\strlen($body) < $readLimit && !$stream->eof()) {
                    $buffer = $stream->read(min(10000, $readLimit - \strlen($body)));
                    if ($buffer === '') {
                        break;
                    }

                    $body .= $buffer;
                }
            } catch (\Throwable $exception) {
                if (SentrySdk::isCancellation($exception)) {
                    $cancellation = $exception;
                } else {
                    throw $exception;
                }
            } finally {
                try {
                    $stream->seek($position);
                } catch (\Throwable $seekException) {
                    if ($cancellation === null) {
                        throw $seekException;
                    }
                }
            }
        } catch (\RuntimeException $exception) {
            if (SentrySdk::isCancellation($exception)) {
                throw $exception;
            }

            return null;
        }

        if ($cancellation !== null) {
            throw $cancellation;
        }

        if (\strlen($body) > $limit) {
            return null;
        }

        return $body;
    }
}
