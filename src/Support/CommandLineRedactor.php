<?php

declare(strict_types=1);

namespace LaravelAtlas\Support;

/**
 * Masks the credentials found in a command line before it is exported:
 * scheduled commands are built at runtime, often with values read from the
 * configuration (`--password=`, `-p` for the MySQL clients, `TOKEN=…`
 * assignments, `scheme://user:password@host`).
 *
 * Best effort: a value passed under a name that does not look secret is kept.
 */
class CommandLineRedactor
{
    public const MASK = '********';

    protected const SENSITIVE_NAME = '[\w.-]*(?:pass|pwd|secret|token|key|credential|auth)[\w.-]*';

    protected const VALUE = '(?:\'[^\']*\'|"[^"]*"|[^\s\'"]+)';

    public static function redact(string $command): string
    {
        $mask = self::MASK;

        // scheme://user:password@host
        $command = (string) preg_replace('~([a-z][a-z0-9+.-]*://[^\s:/@\'"]+:)[^\s@/\'"]+@~i', '$1' . $mask . '@', $command);

        // --password=value, password=value, PGPASSWORD=value
        $command = (string) preg_replace(
            '~((?:^|[\s\'"])-{0,2}' . self::SENSITIVE_NAME . '=)' . self::VALUE . '~i',
            '$1' . $mask,
            $command,
        );

        // --password value
        $command = (string) preg_replace(
            '~((?:^|\s)--' . self::SENSITIVE_NAME . '\s+)(?!-)' . self::VALUE . '~i',
            '$1' . $mask,
            $command,
        );

        // mysql / mysqldump / mariadb clients: -pvalue
        if (preg_match('~\b(?:mysql\w*|mariadb\w*)\b~i', $command) === 1) {
            $command = (string) preg_replace('~((?:^|\s)-p)(?=\S)' . self::VALUE . '~', '$1' . $mask, $command);
        }

        return $command;
    }
}
