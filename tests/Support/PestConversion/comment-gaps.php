<?php

/**
 * Put back the blank lines drift removes between two comments.
 *
 * Usage (from the repo root): php tests/Support/PestConversion/comment-gaps.php <file> [ref=HEAD | path to the original file] [--check]
 *
 * Without the blank line, two separate comments read as one. comment-check doesn't notice,
 * because both comments still exist next to the same code.
 *
 * Reports:
 *   RESTORED   a blank line put back
 *   LOST       with --check: a blank line that is gone; nothing is written
 *   AMBIGUOUS  the original has this pair of comments both with and without a blank line,
 *              so the script can't tell which one this is: check it by hand
 *
 * Run it right after drift: a comment that was reworded since no longer matches its original.
 * Comments that share a line with code are ignored.
 *
 * Exit code 0 when nothing is LOST or AMBIGUOUS, 1 otherwise.
 */
$checkOnly = in_array('--check', $argv, true);
[$script, $file, $ref] = array_values(array_diff($argv, ['--check'])) + [null, null, 'HEAD'];
if ($file === null) {
    fwrite(STDERR, "usage: comment-gaps.php <file> [ref] [--check]\n");
    exit(2);
}

$old = is_file($ref) ? file_get_contents($ref) : shell_exec('git show '.escapeshellarg($ref.':'.$file).' 2>/dev/null');
$new = @file_get_contents($file);
if (! $old || $new === false) {
    fwrite(STDERR, "could not read $file at $ref or in the working tree\n");
    exit(2);
}

/**
 * Every two comments with nothing but whitespace between them.
 *
 * @return list<array{key: string, line: int, gap: bool}>
 */
function commentPairs(string $source): array
{
    $lines = explode("\n", $source);
    $pairs = [];
    $previous = null;
    foreach (token_get_all($source) as $token) {
        if (is_array($token) && $token[0] === T_WHITESPACE) {
            continue;
        }
        if (! is_array($token) || ! in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            $previous = null;

            continue;
        }

        $raw = rtrim($token[1], "\n");
        if (! str_starts_with(ltrim($lines[$token[2] - 1]), strtok($raw, "\n"))) {
            $previous = null;

            continue;
        }

        $comment = [
            'text' => implode("\n", array_map('trim', explode("\n", $raw))),
            'line' => $token[2],
            'end' => $token[2] + substr_count($raw, "\n"),
        ];
        if ($previous !== null) {
            $pairs[] = [
                'key' => $previous['text']."\n\n".$comment['text'],
                'line' => $comment['line'],
                'gap' => $comment['line'] - $previous['end'] > 1,
            ];
        }
        $previous = $comment;
    }

    return $pairs;
}

$separated = [];
$touching = [];
foreach (commentPairs($old) as $pair) {
    if ($pair['gap']) {
        $separated[$pair['key']] = true;
    } else {
        $touching[$pair['key']] = true;
    }
}

$insertBefore = [];
$problems = 0;
foreach (commentPairs($new) as $pair) {
    if ($pair['gap'] || ! isset($separated[$pair['key']])) {
        continue;
    }

    if (isset($touching[$pair['key']])) {
        $problems++;
        $label = 'AMBIGUOUS';
    } elseif ($checkOnly) {
        $problems++;
        $label = 'LOST';
    } else {
        $insertBefore[$pair['line']] = true;
        $label = 'RESTORED';
    }
    echo str_pad($label, 10)." $file:{$pair['line']}\n";
}

if ($insertBefore !== []) {
    $result = [];
    foreach (explode("\n", $new) as $index => $line) {
        if (isset($insertBefore[$index + 1])) {
            $result[] = '';
        }
        $result[] = $line;
    }
    file_put_contents($file, implode("\n", $result));
}

exit($problems === 0 ? 0 : 1);
