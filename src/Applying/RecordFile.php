<?php

namespace AltDesign\Altimiser\Applying;

/**
 * The file a saved record lives in, when it really has one.
 *
 * Statamic works a path out for every entry and term, whether or not anything
 * is stored there: on a database-driven site it is the path the file would have
 * had. Trusting it would send git looking for a file that does not exist, and
 * on a site with no working tree would turn every content change into a
 * skipped one.
 */
class RecordFile
{
    /** The path relative to the project, or null when the record has no file on disk. */
    public static function relative(object $record): ?string
    {
        $path = method_exists($record, 'path') ? $record->path() : null;

        return is_string($path) ? self::existing($path) : null;
    }

    public static function existing(string $path): ?string
    {
        if (! str_starts_with($path, base_path().DIRECTORY_SEPARATOR) || ! is_file($path)) {
            return null;
        }

        return substr($path, strlen(base_path()) + 1);
    }
}
