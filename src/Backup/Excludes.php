<?php

declare(strict_types=1);

namespace BackupBadger\Backup;

use BackupBadger\Storage\Path;

final class Excludes
{
    /** @var list<string> Normalized exclude patterns */
    private readonly array $rules;

    /** @var string Compiled regex for matching */
    private readonly string $regex;

    /**
     * @param list<string> $userRules Raw rules from the schedule option.
     */
    public function __construct(array $userRules = [])
    {
        $this->rules = self::normalize($userRules);
        $this->regex = self::compile($this->rules);
    }

    /**
     * Default paths that are always excluded from file backups.
     *
     * @return list<string>
     */
    public static function defaults(): array
    {
        $defaults = [
            '.git',
            '.svn',
            '.DS_Store',
            'Thumbs.db',
            '.idea',
            '.vscode',
        ];

        $backupDir = Path::backupDir();
        $root = Path::root();

        if (str_starts_with($backupDir, $root)) {
            $defaults[] = ltrim(str_replace($root, '', $backupDir), '/');
        }

        return $defaults;
    }

    /**
     * Test whether a given absolute path should be excluded.
     * Used as the filter callback for RecursiveCallbackFilterIterator.
     */
    public function matches(string $absolutePath): bool
    {
        if ($this->regex === '') {
            return false;
        }

        $root = Path::root();
        $relativePath = $absolutePath;

        if (str_starts_with($absolutePath, $root)) {
            $relativePath = ltrim(substr($absolutePath, strlen($root)), '/');
        }

        return (bool) preg_match($this->regex, $relativePath);
    }

    /**
     * Returns a RecursiveCallbackFilterIterator that rejects excluded paths.
     */
    public function filterIterator(string $directory): \RecursiveIteratorIterator
    {
        $dirIterator = new \RecursiveDirectoryIterator(
            $directory,
            \FilesystemIterator::SKIP_DOTS,
        );

        $filtered = new \RecursiveCallbackFilterIterator(
            $dirIterator,
            fn (\SplFileInfo $file): bool => Path::isInsideRoot($file->getPathname())
                && ! $this->matches($file->getPathname()),
        );

        return new \RecursiveIteratorIterator(
            $filtered,
            \RecursiveIteratorIterator::SELF_FIRST,
        );
    }

    /**
     * Returns the normalized rules (for display in the admin UI).
     *
     * @return list<string>
     */
    public function rules(): array
    {
        return $this->rules;
    }

    /**
     * Merges user-supplied rules with the built-in defaults.
     *
     * @param list<string> $userRules
     * @return self
     */
    public static function withDefaults(array $userRules = []): self
    {
        return new self(array_merge(self::defaults(), $userRules));
    }

    /**
     * Sanitize and deduplicate rules. Each rule is a relative path or
     * filename pattern — no absolute paths, no null bytes, no traversal.
     *
     * @param list<string> $rules
     * @return list<string>
     */
    private static function normalize(array $rules): array
    {
        $normalized = [];

        foreach ($rules as $rule) {
            $rule = trim($rule);

            if ($rule === '' || $rule === '.' || $rule === '..') {
                continue;
            }

            // Strip null bytes
            $rule = str_replace("\0", '', $rule);

            // Reject path traversal
            if (str_contains($rule, '..')) {
                continue;
            }

            // Strip leading slashes — rules are always relative
            $rule = ltrim($rule, '/');

            // Strip trailing slashes — directories match by prefix
            $rule = rtrim($rule, '/');

            if ($rule === '') {
                continue;
            }

            $normalized[] = $rule;
        }

        return array_values(array_unique($normalized));
    }

    /**
     * Compile the list of rules into a single regex.
     *
     * Each rule becomes an alternative that matches:
     *  - The exact relative path
     *  - Any path starting with the rule as a directory prefix
     *  - Any path ending with the rule as a filename/directory component
     *
     * A rule containing * is treated as a glob and converted to regex.
     *
     * @param list<string> $rules
     */
    private static function compile(array $rules): string
    {
        if ($rules === []) {
            return '';
        }

        $alternatives = [];

        foreach ($rules as $rule) {
            $pattern = self::ruleToPattern($rule);
            $alternatives[] = $pattern;
        }

        return '{(' . implode('|', $alternatives) . ')}i';
    }

    /**
     * Convert a single rule into a regex fragment.
     */
    private static function ruleToPattern(string $rule): string
    {
        if (str_contains($rule, '*')) {
            $escaped = preg_quote($rule, '{');
            $glob = str_replace('\\*', '[^/]*', $escaped);
            return '(?:^|/)' . $glob . '(?:/|$)';
        }

        $escaped = preg_quote($rule, '{');

        // Match as: exact path, directory prefix, or trailing component
        return '(?:^' . $escaped . '(?:/|$)' . '|/' . $escaped . '(?:/|$))';
    }
}
