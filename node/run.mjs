#!/usr/bin/env node

/**
 * One role-driven runner shared by every step this language might be
 * asked to play in the cross-language round trip (see
 * ../README.md for the full pipeline). Invoked as:
 *
 *   node run.mjs <role> --schema PATH [--original PATH]
 *     [--in-dxn PATH] [--in-dxnb PATH] [--out-dxn PATH] [--out-dxnb PATH]
 *     [--final-dxn PATH]
 *
 * role = start | relay | finish -- see README.md for exactly what each
 * one reads/writes/compares.
 */

import { readFileSync, writeFileSync, unlinkSync } from 'node:fs';
import { inspect } from 'node:util';
import { decode, encode, decodeBinary, encodeBinary, Registry, Schema, dxnEquals } from 'dextrin';

function fail(message) {
  console.error(message);
  // Not process.exit(1) directly: stdout/stderr writes are async when
  // piped to a file/non-TTY, and an immediate exit() can truncate
  // output still in flight -- setting exitCode and returning lets the
  // process drain its streams naturally before exiting.
  process.exitCode = 1;
  throw new Error(message);
}

function parseArgs(argv) {
  const [role, ...rest] = argv;
  const opts = {};
  for (let i = 0; i < rest.length; i += 2) {
    const name = rest[i]?.replace(/^--/, '');
    if (!name || rest[i + 1] === undefined) fail(`malformed argument near "${rest[i]}"`);
    opts[name] = rest[i + 1];
  }
  return { role, opts };
}

function compileSchema(schemaPath) {
  const doc = decode(readFileSync(schemaPath, 'utf8'));
  const registry = Schema.compile(doc, new Registry());
  // Materialize to a native Map, not the default plain object: a DXN
  // `map` already decodes as a `Map` everywhere else in this library,
  // and only `Map`/registered-class instances are re-encodable by
  // Printer/Encoder without further registration -- a plain object
  // (the default when no materializer is registered) has no DXN
  // representation Printer/Encoder recognizes, so re-encoding a
  // schema-materialized value straight back out would otherwise throw.
  // Elixir's and PHP's own defaults already materialize to their
  // language's native map type (a plain %{} map / a bare array), so
  // this keeps all three runners symmetric rather than papering over
  // a JS-specific gap with special-case handling elsewhere.
  return registry.putStructMaterializer('Widget', (resolved) => new Map(Object.entries(resolved)));
}

function prettyPrint(label, value) {
  console.log(`=== internal representation (${label}) [node/dextrin] ===`);
  console.log(inspect(value, { depth: null, colors: false, maxArrayLength: null, maxStringLength: null }));
}

function assertEqual(a, b, context) {
  if (!dxnEquals(a, b)) {
    console.error(`MISMATCH (${context}): decoded .dxn and .dxnb values differ`);
    console.error('dxn :', inspect(a, { depth: null }));
    console.error('dxnb:', inspect(b, { depth: null }));
    fail(`structural equality check failed (${context})`);
  }
}

const { role, opts } = parseArgs(process.argv.slice(2));
const registry = compileSchema(opts.schema);

switch (role) {
  case 'start': {
    const value = decode(readFileSync(opts.original, 'utf8'), { registry });
    prettyPrint('start', value);
    writeFileSync(opts['out-dxn'], encode(value, { registry, pretty: true }));
    writeFileSync(opts['out-dxnb'], encodeBinary(value, { registry }));
    break;
  }

  case 'relay': {
    const v1 = decode(readFileSync(opts['in-dxn'], 'utf8'), { registry });
    const v2 = decodeBinary(readFileSync(opts['in-dxnb']), { registry });
    unlinkSync(opts['in-dxn']);
    unlinkSync(opts['in-dxnb']);
    assertEqual(v1, v2, 'relay');
    prettyPrint('relay', v1);
    writeFileSync(opts['out-dxn'], encode(v1, { registry, pretty: true }));
    writeFileSync(opts['out-dxnb'], encodeBinary(v1, { registry }));
    break;
  }

  case 'finish': {
    const v1 = decode(readFileSync(opts['in-dxn'], 'utf8'), { registry });
    const v2 = decodeBinary(readFileSync(opts['in-dxnb']), { registry });
    unlinkSync(opts['in-dxn']);
    unlinkSync(opts['in-dxnb']);
    assertEqual(v1, v2, 'finish');
    prettyPrint('finish', v1);

    const finalText = encode(v1, { registry, pretty: true });
    writeFileSync(opts['final-dxn'], finalText);

    const originalValue = decode(readFileSync(opts.original, 'utf8'), { registry });
    const finalValue = decode(readFileSync(opts['final-dxn'], 'utf8'), { registry });
    assertEqual(originalValue, finalValue, 'finish (original vs. final)');

    console.log('ROUND TRIP OK (node/dextrin, finish)');
    unlinkSync(opts['final-dxn']);
    break;
  }

  default:
    fail(`unknown role: ${role}`);
}
