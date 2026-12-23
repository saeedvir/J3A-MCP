<?php

declare(strict_types=1);

namespace Assistant\Mcp\Tool;

use Assistant\Filesystem\FileSearcher;

/**
 * Content search tools (literal and regular expression) requiring the "read" scope.
 */
final class SearchTools
{
    public function __construct(private readonly FileSearcher $searcher)
    {
    }

    public function register(ToolRegistry $registry): void
    {
        $this->registerSearch($registry, false);
        $this->registerSearch($registry, true);
    }

    private function registerSearch(ToolRegistry $registry, bool $regex): void
    {
        $name = $regex ? 'search_regex' : 'search_text';
        $title = $regex ? 'Search files by regex' : 'Search files by text';
        $queryDescription = $regex
            ? 'Regular expression (no delimiters) evaluated line-by-line with PCRE Unicode mode and backtrack limits, e.g. "function\\s+\\w+\\(". Max length: limits.regex_max_pattern_length.'
            : 'Literal text to find on a single line (case-insensitive unless case_sensitive=true). Max 2000 bytes.';

        $properties = [
            'query' => Schema::string($queryDescription, 1, $regex ? 4000 : 2000),
            'paths' => Schema::stringList('Workspace-relative files or directories to search. Defaults to the workspace root.', 50, ['.']),
            'include' => Schema::stringList('Only search files matching these glob patterns (e.g. ["*.php", "src/**"]).', 200),
            'exclude' => Schema::stringList('Skip files matching these glob patterns.', 200),
            'max_results' => Schema::integer('Maximum matches to return. Omit for the configured limit.', 1, 5000),
            'max_depth' => Schema::integer('Maximum directory depth to scan (1-64).', 1, 64, 10),
            'max_files' => Schema::integer('Maximum number of files to scan. Omit for the configured limit.', 1, 1000000),
        ];
        if (!$regex) {
            $properties['case_sensitive'] = Schema::boolean('Use case-sensitive literal matching.', false);
        }
        $schema = Schema::object($properties, ['query']);

        $description = $regex
            ? 'Search workspace text files line-by-line with a regular expression. Returns matching file paths, line and column numbers, matched text and snippets. Skips binary files, oversized files, excluded directories, protected paths and symbolic links. Results are bounded and report truncation.'
            : 'Search workspace text files line-by-line for literal text. Returns matching file paths, line and column numbers, matched text and snippets. Skips binary files, oversized files, excluded directories, protected paths and symbolic links. Results are bounded and report truncation.';

        $registry->register(new ClosureTool(
            $name,
            $title,
            $description,
            $schema,
            ['read'],
            function (array $a) use ($regex): array {
                $allowed = ['query', 'paths', 'include', 'exclude', 'max_results', 'max_depth', 'max_files'];
                if (!$regex) {
                    $allowed[] = 'case_sensitive';
                }
                Input::assertKnown($a, $allowed);
                return $this->searcher->search(
                    Input::optionalStringList($a, 'paths', ['.'], 50, false),
                    Input::requiredString($a, 'query', $regex ? 4000 : 2000, 1),
                    $regex,
                    $regex ? false : Input::optionalBool($a, 'case_sensitive', false),
                    Input::optionalStringList($a, 'include', [], 200),
                    Input::optionalStringList($a, 'exclude', [], 200),
                    Input::optionalInt($a, 'max_results', 0, 0, 5000),
                    Input::optionalInt($a, 'max_depth', 0, 0, 64),
                    Input::optionalInt($a, 'max_files', 0, 0, 1000000)
                );
            },
            FilesystemTools::readOnly()
        ));
    }
}
