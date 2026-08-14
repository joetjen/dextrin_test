#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * One role-driven runner shared by every step this language might be
 * asked to play in the cross-language round trip (see
 * ../README.md for the full pipeline). Invoked as:
 *
 *   php run.php <role> --schema PATH [--original PATH]
 *     [--in-dxn PATH] [--in-dxnb PATH] [--out-dxn PATH] [--out-dxnb PATH]
 *     [--final-dxn PATH]
 *
 * role = start | relay | finish -- see README.md for exactly what each
 * one reads/writes/compares.
 */

require __DIR__ . '/vendor/autoload.php';

use JOetjen\Dextrin\Dextrin;
use JOetjen\Dextrin\Registry;
use JOetjen\Dextrin\Schema;
use JOetjen\Dextrin\Value\DXNList;
use JOetjen\Dextrin\Value\Equality;

/**
 * The one schema-backed struct data/schema.dxns declares (`Widget`),
 * materialized to a real PHP object here -- see compileSchema()'s own
 * comment for why this now matches the elixir/node runners instead of
 * falling back to a generic associative array.
 *
 * Properties are deliberately *not* `readonly`: every `Dextrin::encode()`
 * call re-validates the whole tree by default (`validate: true`), and
 * Schema\Validator::rebuildChecked() writes the (possibly-coerced)
 * checked fields back onto a clone via direct property assignment --
 * see that method's own docblock (src/Schema/Validator.php) for why a
 * `readonly` property makes that throw, a PHP-specific constraint the
 * elixir/node ports don't share.
 *
 * `tags` is typed `DXNList`, not a native `array`, for the same
 * reason: `{:list-of :keyword}` coercion/validation normalizes a
 * `list`-typed field to this library's own canonical `DXNList` value
 * (not a bare array) before rebuildChecked() writes it back -- typing
 * the property `array` would make that same encode-time re-validation
 * throw a type error instead.
 *
 * `note` stays nullable-with-a-default rather than required: every
 * `a_widget`/`a_positional_widget`/`a_second_widget` instance in
 * data/all-types.dxn happens to populate it, so this doesn't hit
 * Validator::resolveField()'s separate "optional field present but
 * null fails its type check" gap -- but a future fixture value that
 * omits `note` entirely would need the property to stay genuinely
 * unset (not assigned null) for encode-time re-validation to pass.
 */
final class Widget
{
    public function __construct(
        public int $id,
        public string $label,
        public DXNList $tags,
        public float $rating,
        public ?string $note,
    ) {
    }
}

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

function readFileContents(string $path): string
{
    $contents = file_get_contents($path);
    if ($contents === false) {
        fail("failed to read {$path}");
    }
    return $contents;
}

/**
 * @param list<string> $argv
 * @return array{role: ?string, opts: array<string, string>}
 */
function parseArgs(array $argv): array
{
    $role = array_shift($argv);
    $opts = [];
    for ($i = 0; $i < count($argv); $i += 2) {
        $name = ltrim($argv[$i], '-');
        if ($name === '' || !isset($argv[$i + 1])) {
            fail("malformed argument near \"{$argv[$i]}\"");
        }
        $opts[$name] = $argv[$i + 1];
    }
    return ['role' => $role, 'opts' => $opts];
}

function compileSchema(string $schemaPath): Registry
{
    $doc = Dextrin::decode(readFileContents($schemaPath));
    // putStructModule() *and* putStructMaterializer() together, not
    // just the materializer alone: registering only the materializer
    // (an earlier version of this file did exactly that) meant
    // Dextrin::encode() had no registered class to recognize on the
    // way back out, so it fell back to naming the re-encoded struct
    // after some other, unrelated rule instead of "Widget" -- losing
    // the wire tag on the very next hop regardless of which language
    // handled it. With both registered, encode recognizes a `Widget`
    // instance directly and re-encodes it as `%Widget{...}` again, so
    // the tag survives every hop -- required here since elixir's and
    // node's own runners register the equivalent pair for their own
    // native struct/class too (`run.sh` randomizes which language
    // plays which role, so any one of the three must be able to
    // decode a `%Widget{...}` that any of the *other* two produced).
    $registry = (new Registry())
        ->putStructModule('Widget', Widget::class)
        ->putStructMaterializer(
            'Widget',
            fn (array $f) => new Widget($f['id'], $f['label'], $f['tags'], $f['rating'], $f['note']),
        );

    return Schema::compile($doc, $registry);
}

function prettyPrint(string $label, mixed $value): void
{
    echo "=== internal representation ({$label}) [php/dextrin] ===\n";
    echo var_export($value, true), "\n";
}

function assertEqual(mixed $a, mixed $b, string $context): void
{
    if (!Equality::dxnEquals($a, $b)) {
        fwrite(STDERR, "MISMATCH ({$context}): decoded .dxn and .dxnb values differ\n");
        fwrite(STDERR, "dxn : " . var_export($a, true) . "\n");
        fwrite(STDERR, "dxnb: " . var_export($b, true) . "\n");
        fail("structural equality check failed ({$context})");
    }
}

/** @var list<string> $argv */
$args = $argv;
array_shift($args); // script name
['role' => $role, 'opts' => $opts] = parseArgs($args);

if (!isset($opts['schema'])) {
    fail('--schema is required');
}
$registry = compileSchema($opts['schema']);

switch ($role) {
    case 'start':
        $value = Dextrin::decode(readFileContents($opts['original']), $registry);
        prettyPrint('start', $value);
        file_put_contents($opts['out-dxn'], Dextrin::encode($value, pretty: true, registry: $registry));
        file_put_contents($opts['out-dxnb'], Dextrin::encodeBinary($value, $registry));
        break;

    case 'relay':
    case 'finish':
        $v1 = Dextrin::decode(readFileContents($opts['in-dxn']), $registry);
        $v2 = Dextrin::decodeBinary(readFileContents($opts['in-dxnb']), $registry);
        assertEqual($v1, $v2, $role);
        prettyPrint($role, $v1);

        if ($role === 'relay') {
            file_put_contents($opts['out-dxn'], Dextrin::encode($v1, pretty: true, registry: $registry));
            file_put_contents($opts['out-dxnb'], Dextrin::encodeBinary($v1, $registry));
        } else {
            $finalText = Dextrin::encode($v1, pretty: true, registry: $registry);
            file_put_contents($opts['final-dxn'], $finalText);

            $originalValue = Dextrin::decode(readFileContents($opts['original']), $registry);
            $finalValue = Dextrin::decode(readFileContents($opts['final-dxn']), $registry);
            assertEqual($originalValue, $finalValue, 'finish (original vs. final)');

            echo "ROUND TRIP OK (php/dextrin, finish)\n";
        }
        break;

    default:
        fail("unknown role: " . ($role ?? '(none)'));
}
