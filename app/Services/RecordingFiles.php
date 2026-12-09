<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;

/**
 * Resolution of stored call recording markers (CDR userfields) to files
 * on disk.
 *
 * Moved out of CdrController so both playback/download and the
 * retention sweep share one set of path rules — basename only, no
 * traversal, validated against the two marker shapes the system writes
 * ('recording:<stem>' for the ogg+wav pair, 'recording:<name>.wav' for
 * a single wav).
 */
final class RecordingFiles
{
    /**
     * Candidate files for a CDR userfield marker, in display order.
     *
     * @return array<int, array{filename: string, path: string, mime: string, format: string}>
     *         [] when $userfield is not a recording marker or its
     *         basename is empty/traversal.
     */
    public static function candidates(string $userfield): array
    {
        if (!str_starts_with($userfield, 'recording:')) { return []; }
        $marker = substr($userfield, strlen('recording:'));
        if ($marker === '' || $marker !== basename($marker) || str_contains($marker, '..')) { return []; }

        if (preg_match('/^[A-Za-z0-9_.-]+\.wav$/D', $marker)) {
            $files = [[$marker, 'audio/wav', 'WAV']];
        } elseif (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,240}$/D', $marker)) {
            $files = [[$marker . '.ogg', 'audio/ogg', 'OPUS'], [$marker . '.wav', 'audio/wav', 'WAV']];
        } else {
            return [];
        }

        $dir = rtrim((string) Config::get('asterisk.recording_dir', '/var/spool/asterisk/monitor/asterisk-panel'), '/\\');
        return array_map(static fn (array $file): array => [
            'filename' => $file[0],
            'path' => $dir . DIRECTORY_SEPARATOR . $file[0],
            'mime' => $file[1],
            'format' => $file[2],
        ], $files);
    }
}