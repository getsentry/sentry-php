<?php

declare(strict_types=1);

namespace Sentry\Serializer\Traits;

use Sentry\Frame;

/**
 * @internal
 */
trait StacktraceFrameSerializerTrait
{
    /**
     * @return array<string, mixed>
     *
     * @phpstan-return array{
     *     filename: string,
     *     lineno: int,
     *     in_app: bool,
     *     abs_path?: string,
     *     function?: string,
     *     raw_function?: string,
     *     pre_context?: string[],
     *     context_line?: string,
     *     post_context?: string[],
     *     vars?: array<string, mixed>
     * }
     */
    protected static function serializeStacktraceFrame(Frame $frame): array
    {
        $result = [
            'filename' => $frame->getFile(),
            'lineno' => $frame->getLine(),
            'in_app' => $frame->isInApp(),
        ];

        $absPath = $frame->getAbsoluteFilePath();
        if ($absPath !== null) {
            $result['abs_path'] = $absPath;
        }

        $functionName = $frame->getFunctionName();
        if ($functionName !== null) {
            $result['function'] = $functionName;
        }

        $rawFunctionName = $frame->getRawFunctionName();
        if ($rawFunctionName !== null) {
            $result['raw_function'] = $rawFunctionName;
        }

        if (!empty($frame->getPreContext())) {
            $result['pre_context'] = $frame->getPreContext();
        }

        $contextLine = $frame->getContextLine();
        if ($contextLine !== null) {
            $result['context_line'] = $contextLine;
        }

        if (!empty($frame->getPostContext())) {
            $result['post_context'] = $frame->getPostContext();
        }

        if (!empty($frame->getVars())) {
            $result['vars'] = $frame->getVars();
        }

        return $result;
    }
}
