<?php

declare(strict_types=1);

/**
 * Writes the example messages to examples/valid, examples/invalid and examples/accepted.
 * Usage: php tools/build.php
 */

require __DIR__ . '/../src/autoload.php';

use Odmp\Examples;

$root = dirname(__DIR__) . '/examples';
foreach (['valid', 'invalid', 'accepted'] as $dir) {
    @mkdir("$root/$dir", 0777, true);
    array_map('unlink', glob("$root/$dir/*.json"));
}

$flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;
$write = fn(string $path, array $env) => file_put_contents($path, json_encode($env, $flags) . "\n");

$valid = Examples::valid();
$byName = [];
foreach ($valid as $name => $env) {
    $write("$root/valid/$name.json", $env);
    $byName[$name] = $env;
    $byName[explode('-', $name)[0]] ??= $env;
}

foreach (Examples::invalidCases() as [$name, $base, $mutate, $code]) {
    $env = $byName[$base];
    $mutate($env);
    $env['_expect'] = ['code' => $code, 'base' => $base];
    $write("$root/invalid/$name.json", $env);
}

foreach (Examples::acceptedCases() as [$name, $base, $mutate]) {
    $env = $byName[$base];
    $before = $env;
    $mutate($env);
    if ($env === $before) {
        throw new RuntimeException("mutation $name changed nothing");
    }
    $env['_expect'] = ['answer' => 'ack', 'base' => $base];
    $write("$root/accepted/$name.json", $env);
}

printf("%d valid, %d invalid, %d accepted examples written to %s\n",
    count($valid), count(Examples::invalidCases()), count(Examples::acceptedCases()), $root);
