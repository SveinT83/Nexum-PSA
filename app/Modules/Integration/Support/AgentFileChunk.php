<?php

namespace App\Modules\Integration\Support;

final class AgentFileChunk
{
    private const BYTES = 512 * 1024;

    /** Takes ownership of an already-authorized local file stream. */
    public static function read($stream, int $offset): array
    {
        abort_unless(is_resource($stream), 404);
        try {
            $size = fstat($stream)['size'] ?? null;
            abort_unless(is_int($size), 503);
            abort_if($offset < 0 || $offset > $size, 422);
            abort_unless(fseek($stream, $offset) === 0, 503);
            $content = stream_get_contents($stream, self::BYTES);
            abort_unless(is_string($content) && strlen($content) === min(self::BYTES, $size - $offset), 503);
        } finally {
            fclose($stream);
        }
        $next = $offset + strlen($content);

        return ['size_bytes' => $size, 'offset' => $offset, 'content_base64' => base64_encode($content),
            'next_offset' => $next < $size ? $next : null];
    }
}
