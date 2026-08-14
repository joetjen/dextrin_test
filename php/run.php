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
use JOetjen\Dextrin\Value\Equality;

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
    // Deliberately no putStructModule()/putStructMaterializer() here:
    // the unmodified default (a bare associative array keyed by field
    // name) is exactly the same materialization every language in
    // this pipeline falls back to when no custom materializer is
    // registered -- Elixir's own `materialize_result(resolved, nil)`
    // and node-dextrin's `Validator.materialize` with no materializer
    // both produce the equivalent plain string-keyed map. A custom
    // PHP-only materializer (an earlier version of this file built a
    // `Widget` class instance instead) breaks that cross-language
    // symmetry: once the value passes through any other language's
    // struct-name-only re-encode, it comes back as a bare map with no
    // way to regain "Widget" identity, so a later comparison against
    // this materializer's own object shape can never match. Also,
    // registering putStructModule() would make Dextrin::encode()'s
    // automatic whole-tree validation (default validate: true)
    // re-check every registered instance's fields against the schema
    // on the way *out* too -- and a PHP object property has no clean
    // way to represent "field absent" the way array_key_exists() can,
    // so an optional field's `null` (present, just unset) would fail
    // that re-check even though it's valid. Without a registered
    // module, the encoder falls back to naming the struct after its
    // own short class name instead, which nothing here relies on.
    return Schema::compile($doc, new Registry());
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
        unlink($opts['in-dxn']);
        unlink($opts['in-dxnb']);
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
            unlink($opts['final-dxn']);
        }
        break;

    default:
        fail("unknown role: " . ($role ?? '(none)'));
}
