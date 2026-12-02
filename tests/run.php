<?php

declare(strict_types=1);

/**
 * Test runner without dependencies. Usage: php tests/run.php
 * Run `php tools/build.php` first to regenerate the examples.
 */

require __DIR__ . '/../src/autoload.php';

use Odmp\Examples;
use Odmp\Json;
use Odmp\SchemaCheck;
use Odmp\Receiver;
use Odmp\Rules;
use Odmp\Stats;
use Odmp\Validator;

$pass = 0;
$fail = [];
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail[] = $name . ($detail !== '' ? " -> $detail" : '');
}

$g = fn(array $o = []) => $o + ['start_score' => 501, 'in' => 'straight', 'out' => 'double', 'bull' => '25_50'];

// ------------------------------------------------------------ rules (7.2)
check('T20 scores 60', Rules::sectorValue('T20', '25_50') === 60);
check('25 scores 25 under 25_50', Rules::sectorValue('25', '25_50') === 25);
check('25 scores 50 under 50_50', Rules::sectorValue('25', '50_50') === 50);
check('25 is a double under 50_50', Rules::isDouble('25', '50_50'));
check('25 is no double under 25_50', !Rules::isDouble('25', '25_50'));
check('Bull is a double', Rules::isDouble('Bull', '25_50'));
check('master accepts treble', Rules::satisfies('master', 'T7', '25_50'));
check('master rejects single', !Rules::satisfies('master', 'S20', '25_50'));
check('23 is no dart score', !isset(Rules::dartScores()[23]));
check('179 is no visit score', !isset(Rules::visitScores(3)[179]));
check('180 is a visit score', isset(Rules::visitScores(3)[180]));
check('170 is a 3-dart double-out checkout', isset(Rules::checkoutScores(3, 'double')[170]));
check('169 is no double-out checkout', !isset(Rules::checkoutScores(3, 'double')[169]));
check('159 is no double-out checkout', !isset(Rules::checkoutScores(3, 'double')[159]));
check('180 is a master-out checkout', isset(Rules::checkoutScores(3, 'master')[180]));
check('110 is a 2-dart double-out checkout', isset(Rules::checkoutScores(2, 'double')[110]));
check('100 is no 1-dart checkout', !isset(Rules::checkoutScores(1, 'double')[100]));

// ------------------------------------------------------------ sender scoring (7.2)
$p = Rules::playVisit(['S20', 'D20', 'T20'], 301, false, $g(['in' => 'double']));
check('double in: darts before entry score 0', $p['scores'] === [0, 40, 60] && $p['score'] === 100 && $p['entered']);
$p = Rules::playVisit(['S19'], 20, true, $g());
check('remaining 1 under double out is a bust', $p['bust'] && $p['score'] === 0 && $p['remaining'] === 20);
$p = Rules::playVisit(['S20'], 20, true, $g());
check('reaching 0 on a single under double out is a bust', $p['bust']);
$p = Rules::playVisit(['S20'], 20, true, $g(['out' => 'straight']));
check('straight out finishes on a single', !$p['bust'] && $p['remaining'] === 0);
$p = Rules::playVisit(['S5', 'D10'], 25, true, $g());
check('checkout on second dart counts 2 darts', $p['remaining'] === 0 && $p['thrown'] === 2);
$p = Rules::playVisit(['T20', 'S1', 'S5'], 62, true, $g());
check('bust ends the visit at the busting dart', $p['bust'] && $p['thrown'] === 2);
$p = Rules::playVisit(['D20', 'T20'], 50, false, $g(['in' => 'double']));
check('bust voids an entry made in the same visit', $p['bust'] && $p['entered'] === false);
$p = Rules::playVisit(['25'], 50, true, $g(['bull' => '50_50']));
check('25 finishes 50 under 50_50 and double out', $p['remaining'] === 0);
$p = Rules::playVisit(['T10'], 30, true, $g(['out' => 'master']));
check('master out finishes on a treble', $p['remaining'] === 0);

// ------------------------------------------------------------ statistics (8)
$mini = [
    'game' => $g(['start_score' => 101]),
    'sides' => [['side' => 1, 'players' => [['name' => 'A']]], ['side' => 2, 'players' => [['name' => 'B']]]],
    'legs' => [[
        'leg' => 1, 'set' => null, 'starter_side' => 1, 'winner_side' => 1, 'ended_by' => 'checkout',
        'visits' => [
            ['side' => 1, 'player' => ['name' => 'A'], 'score' => 60, 'remaining' => 41, 'bust' => false, 'darts_thrown' => 3,
                'darts' => [['score' => 20, 'sector' => 'S20'], ['score' => 20], ['score' => 20]]],
            ['side' => 2, 'player' => ['name' => 'B'], 'score' => 45, 'remaining' => 56, 'bust' => false, 'darts_thrown' => 3,
                'darts' => [['score' => 15], ['score' => 15], ['score' => 15]]],
            ['side' => 1, 'player' => ['name' => 'A'], 'score' => 0, 'remaining' => 41, 'bust' => true, 'darts_thrown' => 3,
                'darts' => [['score' => 1], ['score' => 20], ['score' => 20]]],
            ['side' => 2, 'player' => ['name' => 'B'], 'score' => 0, 'remaining' => 56, 'bust' => false, 'darts_thrown' => 3,
                'darts' => [['score' => 0], ['score' => 0], ['score' => 0]]],
            ['side' => 1, 'player' => ['name' => 'A'], 'score' => 41, 'remaining' => 0, 'bust' => false, 'darts_thrown' => 2,
                'darts' => [['score' => 1], ['score' => 40, 'sector' => 'D20']]],
        ],
    ]],
];
$s = Stats::compute($mini)['players']['n:a'];
check('average = points / darts * 3', $s['points'] === 101 && $s['darts'] === 8 && $s['average'] === 37.88, json_encode($s));
check('bust counts 3 darts', $s['darts'] === 8);
check('first 9 covers the first three visits', $s['first9_points'] === 101 && $s['first9_darts'] === 8);
check('checkout and best leg', $s['checkouts'] === [41] && $s['best_leg'] === 8);
// Checkout attempts: visit 1 (101, 81, 61) none; visit 3 starts at 41: dart 1 (41) no, dart 2 (40) and dart 3 (20) yes,
// the single 20 busts; visit 5: dart 1 (41) no, dart 2 (40) yes and hits. Total 3 attempts, 1 hit.
check('checkout attempts derived from dart scores', $s['checkout_attempts'] === 3 && $s['checkout_hits'] === 1, json_encode([$s['checkout_attempts'], $s['checkout_hits']]));
$h = Stats::highlights(['high_visits' => [180, 140, 162], 'checkouts' => [121, 40], 'won_leg_darts' => [18, 25]]);
check('highlights: 162+, finish 100+, legs <= 21 darts', $h === ['high_scores' => [180, 162], 'high_finishes' => [121], 'low_dart_legs' => [18]]);

// ------------------------------------------------------------ examples
$root = dirname(__DIR__) . '/examples';
$validator = new Validator();
$valid = [];
foreach (glob("$root/valid/*.json") as $file) {
    $env = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    $valid[basename($file, '.json')] = $env;
    $issues = $validator->validate($env);
    check('valid example ' . basename($file), !$issues, json_encode($issues[0] ?? null));
}
check('examples exist', count($valid) >= 20, (string)count($valid));

foreach (glob("$root/invalid/*.json") as $file) {
    $env = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    $expect = $env['_expect'];
    unset($env['_expect']);
    $issues = $validator->validate($env);
    check('invalid example ' . basename($file) . " -> {$expect['code']}",
        ($issues[0]['code'] ?? null) === $expect['code'], json_encode($issues));
}

foreach (glob("$root/accepted/*.json") as $file) {
    $env = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    unset($env['_expect']);
    $issues = $validator->validate($env);
    check('rule violation accepted (sender responsibility) ' . basename($file), !$issues, json_encode($issues));
}
// ------------------------------------------------------------ receiver (9)
$seq = array_values(Examples::live());
// 0-3 snapshots, 4 open visit, 5 completed, 6 corrected, 7 deleted
$id = $seq[0]['payload']['match_id'];
$r = new Receiver();
foreach (array_slice($seq, 0, 6) as $i => $env) {
    $a = $r->handle($env);
    check("live message $i accepted", ($a['stale'] ?? null) === false, json_encode($a));
}
check('stored match is final', $r->match($id)['result']['outcome'] === 'won');
check('late snapshot is stale', $r->handle($seq[2])['stale'] === true);
check('duplicate completion is stale', $r->handle($seq[5])['stale'] === true);
check('correction applied', $r->handle($seq[6])['stale'] === false
    && $r->match($id)['sides'][1]['players'][0]['name'] === 'John R. Doe');
check('deletion applied', $r->handle($seq[7])['stale'] === false && $r->isWithdrawn($id));
check('late completion after deletion is stale', $r->handle($seq[5])['stale'] === true && $r->isWithdrawn($id));

$r = new Receiver();
$r->handle($seq[5]);
$reopen = $seq[3];
$reopen['payload']['revision'] = 99;
check('updated with higher revision reopens a finished match', $r->handle($reopen)['stale'] === false
    && $r->match($id)['result']['outcome'] === 'in_progress');

$r = new Receiver();
$r->handle($seq[5]);
$lost = $seq[6];
$lost['payload']['revision'] = 1;
$a = $r->handle($lost);
check('stale ack names the held revision', $a === ['type' => 'ack', 'stale' => true, 'revision' => 6], json_encode($a));
$lost['payload']['revision'] = $a['revision'] + 1;
check('sender resynchronises above the named revision', $r->handle($lost)['stale'] === false);

$fx = $valid['16-fixture-ranked-local-time'];
$other = $fx;
$other['payload']['match_id'] = Examples::uuid('other');
$r = new Receiver();
check('first match for a fixture accepted', $r->handle($fx)['stale'] === false);
$a = $r->handle($other);
check('second match for the same fixture rejected', $a['type'] === 'reject' && $a['code'] === 'fixture_taken', json_encode($a));
$r->handle(Examples::envelope('match.deleted', ['match_id' => $fx['payload']['match_id'], 'revision' => 2], 1));
check('withdrawing releases the fixture', $r->handle($other)['stale'] === false);

$r = new Receiver();
$del = Examples::envelope('match.deleted', ['match_id' => $id, 'revision' => 3], 1);
check('deletion of an unknown match is acked', $r->handle($del)['stale'] === false);
check('earlier snapshot after that deletion is stale', $r->handle($seq[1])['stale'] === true);

$r = new Receiver();
$bad = $seq[0];
$bad['payload']['legs'][0]['visits'][0]['remaining'] += 1;
$a = $r->handle($bad);
check('invalid snapshot rejected', $a['type'] === 'reject' && $a['code'] === 'inconsistent_result', json_encode($a));
check('rejected revision is not kept', $r->handle($seq[0])['stale'] === false);

$r = new Receiver();
check('correction without earlier match is stored like a completion', $r->handle($seq[6])['stale'] === false && $r->match($id) !== null);

$open = $seq[4]['payload'];
$withOpen = Stats::compute($open)['sides'];
$closed = $open;
$l = count($closed['legs']) - 1;
array_pop($closed['legs'][$l]['visits']);
check('statistics ignore the open visit', Stats::compute($closed)['sides'] === $withOpen);

// ------------------------------------------------------------ order of checks (9, rule 11)
$r = new Receiver();
$r->handle($seq[5]);
$garbled = $seq[5];
$garbled['payload']['legs'][0]['visits'][0]['remaining'] += 7;
$garbled['payload']['detail_level'] = 'stats';
$a = $r->handle($garbled);
check('duplicate with a changed body is stale, the revision is checked before the format',
    $a === ['type' => 'ack', 'stale' => true, 'revision' => $seq[5]['payload']['revision']], json_encode($a));
$a = $r->handle(['protocol' => 'odmp/2'] + $seq[5]);
check('protocol is checked before the revision', ($a['code'] ?? null) === 'unsupported_version', json_encode($a));
$noRev = $seq[5];
unset($noRev['payload']['revision']);
check('missing revision is invalid_message before the revision check', ($r->handle($noRev)['code'] ?? null) === 'invalid_message');
check('a message that is not an object is refused, not a crash', ($r->handle('x')['code'] ?? null) === 'invalid_message');

// restoring a withdrawn match (9, rule 6)
$r = new Receiver();
$r->handle($seq[5]);
$r->handle($seq[7]);
$restore = $seq[6];
$restore['payload']['revision'] = 50;
check('higher revision restores a withdrawn match', $r->handle($restore)['stale'] === false && !$r->isWithdrawn($id)
    && $r->match($id)['sides'][1]['players'][0]['name'] === 'John R. Doe');
$r = new Receiver();
$r->handle($fx);
$r->handle(Examples::envelope('match.deleted', ['match_id' => $fx['payload']['match_id'], 'revision' => 2], 1));
$r->handle($other);
$back = $fx;
$back['payload']['revision'] = 3;
$a = $r->handle($back);
check('restoring a match whose fixture is now taken is refused with fixture_taken', ($a['code'] ?? null) === 'fixture_taken', json_encode($a));
check('the refused restore keeps the match withdrawn', $r->isWithdrawn($fx['payload']['match_id']));

// I-JSON (section 5)
$body = json_encode($seq[0], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$r = new Receiver();
check('raw body accepted', ($r->handleRaw($body)['stale'] ?? null) === false);
$dup = preg_replace('/^\{/', '{"type":"match.deleted",', $body);
check('duplicate member name refused', ($r->handleRaw($dup)['code'] ?? null) === 'invalid_message');
$dupEscaped = str_replace('"revision":1,', '"revision":1,"revision":2,', $body);
check('duplicate member name written with an escape refused', $dupEscaped !== $body && ($r->handleRaw($dupEscaped)['code'] ?? null) === 'invalid_message');
check('same name in different objects is no duplicate', Json::duplicateMember('{"a":{"a":1},"b":[{"a":1},{"a":2}],"c":"{\"a\":1,\"a\":2}"}') === null);
check('duplicate after an escaped quote found', Json::duplicateMember('{"x":"say \"hi\"","x":1}') === 'x');
check('byte order mark refused', ($r->handleRaw("\xEF\xBB\xBF" . $body)['code'] ?? null) === 'invalid_message');
check('invalid UTF-8 refused', ($r->handleRaw(str_replace('Jane', "Ja\xFFne", $body))['code'] ?? null) === 'invalid_message');
check('unpaired surrogate refused', ($r->handleRaw(str_replace('Jane', 'Ja\ud800ne', $body))['code'] ?? null) === 'invalid_message');
$deep = '{"a":' . str_repeat('[', 40) . str_repeat(']', 40) . '}';
check('nesting deeper than 32 refused', Json::decode($deep)[1] !== null);
check('the deepest example stays within the limit', Json::decode(json_encode($valid['01-singles-501-throws-sectors']))[1] === null);
check('body above max_message_bytes refused with too_large before parsing', ($r->handleRaw(str_repeat('{', 2000), 1000)['code'] ?? null) === 'too_large');
check('body that is not JSON refused', ($r->handleRaw('not json')['code'] ?? null) === 'invalid_message');

// ------------------------------------------------------------ players (section 12)
$create = fn(string $name, string $ext, string $client = 'example-sender') =>
    Examples::envelope('player.create', ['name' => $name, 'external_id' => $ext], 3, $client);
$r = new Receiver();
$a = $r->handle($create('Jane Doe', 'scorer-7'));
check('new player is created with an id from the receiver',
    $a['type'] === 'player.ack' && $a['created'] === true && $a['player']['name'] === 'Jane Doe'
    && $a['player']['id'] === 'p-1001' && $a['player']['external_id'] === 'scorer-7' && $a['player']['client'] === 'example-sender', json_encode($a));
$b = $r->handle($create('Jane Doe', 'scorer-7'));
check('repeating the request returns the same player, created = false', $b['created'] === false && $b['player'] === $a['player'], json_encode($b));
$b = $r->handle($create('Jane D.', 'scorer-7'));
check('a repeat with another name changes nothing', $b['created'] === false && $b['player']['name'] === 'Jane Doe');
$b = $r->handle($create('John Doe', 'scorer-7', 'other-sender'));
check('external_id is scoped to the client', $b['created'] === true && $b['player']['id'] === 'p-1002', json_encode($b));
$c = $r->handle($create(' john  DOE ', 'scorer-8'));
check('a name of another player is rejected with player_conflict and lists the players',
    $c['type'] === 'reject' && $c['code'] === 'player_conflict' && array_column($c['players'], 'id') === ['p-1002'], json_encode($c));
check('rejected creation creates nothing', count($r->players()->all()) === 2);
$reg = new Receiver();
$reg->players()->add('Richard Roe');
$c = $reg->handle($create('Richard Roe', 'scorer-9'));
check('a player added in the receiver is found by name and conflicts', ($c['code'] ?? null) === 'player_conflict' && $c['players'][0]['id'] === 'p-1001');
check('player.create without external_id is invalid_message', ($r->handle(Examples::envelope('player.create', ['name' => 'X'], 3))['code'] ?? null) === 'invalid_message');
check('player.create with a blank name is invalid_message', ($r->handle($create(' ', 'scorer-1'))['code'] ?? null) === 'invalid_message');
check('player.create needs no revision', ($r->handle($create('Jane Roe', 'scorer-2'))['created'] ?? null) === true);

$withIds = $valid['22-singles-player-ids'];
$r = new Receiver();
$a = $r->handle($withIds);
check('match with unknown player ids is rejected with unknown_player', ($a['code'] ?? null) === 'unknown_player' && $a['member'] === 'sides[0].players[0]', json_encode($a));
check('rejected revision is not kept for unknown_player', $r->revision($withIds['payload']['match_id']) === null);
$r->players()->add('Jane Doe');
$r->players()->add('John Doe');
check('match with known player ids is accepted', ($r->handle($withIds)['stale'] ?? null) === false);
$r = new Receiver();
check('match without ids is accepted by default', ($r->handle($valid['03-singles-501-visits'])['stale'] ?? null) === false);
$strict = new Receiver(idRequired: true);
$a = $strict->handle($valid['03-singles-501-visits']);
check('a receiver that requires ids refuses a player without id', ($a['code'] ?? null) === 'unknown_player', json_encode($a));
check('deletion needs no player check', ($strict->handle($valid['20-live-7-deleted'])['stale'] ?? null) === false);
$twice = $withIds;
$twice['payload']['sides'][1]['players'][0] = ['id' => 'p-1001'];
check('two players with the same id are one identity', in_array('invalid_message', array_column((new Validator())->validate($twice), 'code'), true));

// ------------------------------------------------------------ schema (section 15)
$schema = json_decode(file_get_contents(dirname(__DIR__) . '/schema/odmp-1.schema.json'), true, 512, JSON_THROW_ON_ERROR);
foreach (['valid', 'accepted'] as $dir) {
    foreach (glob("$root/$dir/*.json") as $file) {
        $env = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        unset($env['_expect']);
        $errors = SchemaCheck::validate($env, $schema);
        check("schema accepts $dir/" . basename($file), !$errors, $errors[0] ?? '');
    }
}
// format errors the schema cannot express: they need player identity, side numbering or cross-references
$beyondSchema = ['duplicate-player', 'sides-numbered-with-gap', 'set-winners-unknown-side', 'set-winners-without-sets', 'sent-at-out-of-range'];
$schemaRejects = 0;
$invalidMessages = 0;
foreach (glob("$root/invalid/*.json") as $file) {
    $env = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    if (in_array(basename($file, '.json'), $beyondSchema, true)
        || !in_array($env['_expect']['code'], ['invalid_message', 'unsupported_version', 'unsupported_capability', 'unsupported_rules'], true)) {
        continue;
    }
    unset($env['_expect']);
    $invalidMessages++;
    $schemaRejects += SchemaCheck::validate($env, $schema) ? 1 : 0;
}
check('schema refuses every format error among the invalid examples', $schemaRejects === $invalidMessages, "$schemaRejects of $invalidMessages");

// ------------------------------------------------------------ summary
foreach ($fail as $f) {
    echo "FAIL $f\n";
}
printf("%d passed, %d failed\n", $pass, count($fail));
exit($fail ? 1 : 0);
