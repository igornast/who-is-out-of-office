<?php

declare(strict_types=1);

/**
 * @return list<string>
 */
function hardcodedTemplateTextAllowlist(): array
{
    static $allowlist = ["Who's", 'OOO', "Who's OOO App", 'Who is ooo'];

    return $allowlist;
}

/**
 * @return array<string, list<string>>
 */
function hardcodedTemplateAttributeAllowlist(): array
{
    static $allowlist = [
        'alt' => ["Who's OOO"],
        'placeholder' => ['U0123456789'],
    ];

    return $allowlist;
}

function normalizeHardcodedTemplateText(string $text): string
{
    $normalized = preg_replace(
        '/\s+/u',
        ' ',
        html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
    );

    if (null === $normalized) {
        throw new RuntimeException(preg_last_error_msg());
    }

    return trim($normalized);
}

/**
 * @param list<array{line: int, kind: string, text: string}> $violations
 */
function addHardcodedTemplateTextViolation(array &$violations, string $stripped, int $start, int $end): void
{
    $text = normalizeHardcodedTemplateText(substr($stripped, $start, $end - $start));
    if ('' === $text || 1 !== preg_match('/\p{L}/u', $text) || in_array($text, hardcodedTemplateTextAllowlist(), true)) {
        return;
    }

    $textLineStart = $start;
    while ($textLineStart < $end && ctype_space($stripped[$textLineStart])) {
        ++$textLineStart;
    }

    $violations[] = [
        'line' => 1 + substr_count(substr($stripped, 0, $textLineStart), "\n"),
        'kind' => 'text',
        'text' => $text,
    ];
}

/**
 * @param list<array{line: int, kind: string, text: string}> $violations
 */
function addHardcodedTemplateAttributeViolations(array &$violations, string $tag, int $line): void
{
    $matches = [];
    if (false === preg_match_all(
        '/([A-Za-z_:][\w:.-]*)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+)))?/',
        substr($tag, 1, -1),
        $matches,
        PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL,
    )) {
        throw new RuntimeException(preg_last_error_msg());
    }

    foreach ($matches as $match) {
        $name = strtolower($match[1]);
        if (!in_array($name, ['aria-label', 'title', 'alt', 'placeholder'], true)) {
            continue;
        }

        $value = $match[2] ?? $match[3] ?? $match[4] ?? null;
        if (null === $value) {
            continue;
        }

        $normalizedValue = normalizeHardcodedTemplateText($value);
        $allowlistedValues = hardcodedTemplateAttributeAllowlist()[$name] ?? [];
        if ('' === $normalizedValue || 1 !== preg_match('/\p{L}/u', $normalizedValue) || in_array($normalizedValue, $allowlistedValues, true)) {
            continue;
        }

        $violations[] = [
            'line' => $line,
            'kind' => $name,
            'text' => $normalizedValue,
        ];
    }
}

/**
 * @return list<array{line: int, kind: string, text: string}>
 */
function findHardcodedTemplateStrings(string $contents): array
{
    $stripped = preg_replace_callback(
        [
            '/\{#.*?#\}|\{\{.*?\}\}|\{%.*?%\}/s',
            '/<!--.*?-->|<(script|style|svg)\b[^>]*>.*?<\/\1\s*>/is',
        ],
        static fn (array $match): string => str_repeat("\n", substr_count($match[0], "\n")),
        $contents,
    );

    if (null === $stripped) {
        throw new RuntimeException(preg_last_error_msg());
    }

    $tags = [];
    if (false === preg_match_all('/<(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/', $stripped, $tags, PREG_OFFSET_CAPTURE)) {
        throw new RuntimeException(preg_last_error_msg());
    }

    /** @var list<array{0: string, 1: int}> $tagMatches */
    $tagMatches = $tags[0];
    $violations = [];
    $textStart = 0;

    foreach ($tagMatches as [$tag, $tagStart]) {
        addHardcodedTemplateTextViolation($violations, $stripped, $textStart, $tagStart);
        addHardcodedTemplateAttributeViolations(
            $violations,
            $tag,
            1 + substr_count(substr($stripped, 0, $tagStart), "\n"),
        );
        $textStart = $tagStart + strlen($tag);
    }

    addHardcodedTemplateTextViolation($violations, $stripped, $textStart, strlen($stripped));

    return $violations;
}

it('detects hardcoded text and checked attribute values', function (string $source): void {
    expect(findHardcodedTemplateStrings($source))->not->toBeEmpty();
})->with([
    '<p>Hello</p>',
    '<small>{{ years }}y</small>',
    '<button aria-label="Close"></button>',
    "<button aria-label='Close'></button>",
    "<button\n    aria-label=\"Close\"\n></button>",
    '<button data-action="click->foo#bar" alt="QR Code"></button>',
    '<input placeholder="you@company.com">',
]);

it('throws when template text cannot be normalized', function (): void {
    expect(static fn (): array => findHardcodedTemplateStrings("<p>\xFF</p>"))
        ->toThrow(RuntimeException::class, 'Malformed UTF-8 characters');
});

it('reports a text node on the line where its first non-whitespace character starts', function (): void {
    expect(findHardcodedTemplateStrings("<div>\n    Hello\n</div>"))->toBe([
        ['line' => 2, 'kind' => 'text', 'text' => 'Hello'],
    ]);
});

it('ignores translated expressions, comments, code elements, entities, and allowlisted values', function (string $source): void {
    expect(findHardcodedTemplateStrings($source))->toBe([]);
})->with([
    "<p>{{ 'x'|trans }}</p>",
    '<p aria-label="{{ \'x\'|trans }}"></p>',
    '<p>{# comment text #}</p>',
    '{% if a > b %}<p>{{ value }}</p>{% endif %}',
    '<script>const text = "Hello";</script>',
    '<style>.hello { color: red; }</style>',
    '<svg><text>Hello</text></svg>',
    '<!-- comment text --><p>&middot;</p>',
    '<button onclick="setAttribute(\'placeholder\', \'xxxx-xxxx\')" aria-label="{{ \'x\'|trans }}"></button>',
    '<button data-value="a > b" aria-label="{{ \'x\'|trans }}"></button>',
    '<p>Who\'s</p><p>OOO</p><title>Who\'s OOO App</title><p>Who is ooo</p>',
    '<img alt="Who\'s OOO"><input placeholder="U0123456789">',
]);

it('contains no hardcoded user-facing strings in Twig templates', function (): void {
    $violations = [];
    $scannedFiles = 0;
    $directories = [
        dirname(__DIR__, 2).'/src',
        dirname(__DIR__, 2).'/templates',
    ];

    foreach ($directories as $directory) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            if ('twig' !== $file->getExtension()) {
                continue;
            }

            ++$scannedFiles;
            $contents = file_get_contents($file->getPathname());
            if (false === $contents) {
                throw new RuntimeException(sprintf('Unable to read template file: %s', $file->getPathname()));
            }

            foreach (findHardcodedTemplateStrings($contents) as $violation) {
                $violations[] = sprintf(
                    '%s:%d: %s %s',
                    str_replace(dirname(__DIR__, 2).'/', '', $file->getPathname()),
                    $violation['line'],
                    $violation['kind'],
                    $violation['text'],
                );
            }
        }
    }

    expect($scannedFiles)->toBeGreaterThan(0)
        ->and($violations)->toBe([], implode("\n", $violations));
});
