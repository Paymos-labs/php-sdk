<?php

declare(strict_types=1);

use Paymos\Plugin\EnvironmentGuard;

function test_environment_guard_exposes_canonical_constants()
{
    assertSameValue('sandbox', EnvironmentGuard::SANDBOX, 'SANDBOX constant must equal sandbox.');
    assertSameValue('live', EnvironmentGuard::LIVE, 'LIVE constant must equal live.');
}

function test_environment_guard_normalizes_valid_environments_with_case_and_whitespace()
{
    assertSameValue('sandbox', EnvironmentGuard::normalize('sandbox'), 'exact sandbox must normalize to sandbox.');
    assertSameValue('live', EnvironmentGuard::normalize('live'), 'exact live must normalize to live.');
    assertSameValue('sandbox', EnvironmentGuard::normalize('  SANDBOX  '), 'uppercase/whitespace sandbox must normalize.');
    assertSameValue('live', EnvironmentGuard::normalize("\tLiVe\r\n"), 'mixed-case/whitespace live must normalize.');
}

function test_environment_guard_normalize_fails_closed_on_invalid_and_non_string_values()
{
    $invalid = array(
        null,
        '',
        '   ',
        'test',
        'testnet',
        'production',
        'prod',
        'staging',
        'sandbox live',
        "live\0",
        "\0sandbox",
        true,
        false,
        0,
        1,
        1.5,
        array(),
        array('live'),
        new stdClass(),
    );

    foreach ($invalid as $value) {
        assertSameValue('', EnvironmentGuard::normalize($value), 'invalid environment value must normalize to empty string.');
    }
}

function test_environment_guard_allows_only_matching_valid_environments()
{
    assertTrueValue(
        EnvironmentGuard::isSettlementAllowed('live', 'live'),
        'live attempt must be allowed when active environment is live.'
    );
    assertTrueValue(
        EnvironmentGuard::isSettlementAllowed('sandbox', 'sandbox'),
        'sandbox attempt must be allowed when active environment is sandbox.'
    );
    assertTrueValue(
        EnvironmentGuard::isSettlementAllowed('  LIVE ', "\tlive\n"),
        'normalized matching live environments must be allowed.'
    );
    assertTrueValue(
        EnvironmentGuard::isSettlementAllowed('Sandbox', ' SANDBOX '),
        'normalized matching sandbox environments must be allowed.'
    );
}

function test_environment_guard_blocks_cross_environment_and_disconnected_settlement()
{
    assertFalseValue(
        EnvironmentGuard::isSettlementAllowed('sandbox', 'live'),
        'sandbox attempt must never settle when active environment is live.'
    );
    assertFalseValue(
        EnvironmentGuard::isSettlementAllowed('live', 'sandbox'),
        'live attempt must never auto-settle when active environment is sandbox.'
    );
    assertFalseValue(
        EnvironmentGuard::isSettlementAllowed('SANDBOX', 'LIVE'),
        'case-variant sandbox attempt must never settle in live.'
    );

    // Disconnected / empty / null active environments must fail closed.
    foreach (array(null, '', '   ', 'disconnected') as $disconnected) {
        assertFalseValue(
            EnvironmentGuard::isSettlementAllowed('sandbox', $disconnected),
            'sandbox attempt must fail closed when active environment is disconnected.'
        );
        assertFalseValue(
            EnvironmentGuard::isSettlementAllowed('live', $disconnected),
            'live attempt must fail closed when active environment is disconnected.'
        );
    }

    // Missing, invalid, or identical non-canonical values must fail closed.
    $invalidPairs = array(
        array(null, 'live'),
        array('', 'live'),
        array(null, 'sandbox'),
        array('', 'sandbox'),
        array(null, null),
        array('', ''),
        array('test', 'test'),
        array('production', 'production'),
        array('live', 'production'),
        array('sandbox', 'test'),
        array(true, true),
        array(false, false),
        array(0, 0),
        array(1, 1),
        array(array('live'), array('live')),
    );

    foreach ($invalidPairs as $pair) {
        assertFalseValue(
            EnvironmentGuard::isSettlementAllowed($pair[0], $pair[1]),
            'invalid or unknown environment pair must fail closed.'
        );
    }
}

function test_environment_guard_matches_strict_boolean_is_test()
{
    assertTrueValue(
        EnvironmentGuard::matchesIsTest(true, 'sandbox'),
        'is_test=true must match sandbox.'
    );
    assertTrueValue(
        EnvironmentGuard::matchesIsTest(false, 'live'),
        'is_test=false must match live.'
    );
    assertTrueValue(
        EnvironmentGuard::matchesIsTest(true, '  SANDBOX  '),
        'is_test=true must match normalized sandbox.'
    );
    assertTrueValue(
        EnvironmentGuard::matchesIsTest(false, "\tLive\n"),
        'is_test=false must match normalized live.'
    );

    assertFalseValue(
        EnvironmentGuard::matchesIsTest(true, 'live'),
        'is_test=true must be rejected in live.'
    );
    assertFalseValue(
        EnvironmentGuard::matchesIsTest(false, 'sandbox'),
        'is_test=false must be rejected in sandbox.'
    );
}

function test_environment_guard_rejects_null_non_bool_and_invalid_env_in_matches_is_test()
{
    $nonBoolValues = array(
        null,
        0,
        1,
        'false',
        'true',
        '0',
        '1',
        '',
        array(),
        array(true),
        array(false),
        0.0,
        1.0,
        new stdClass(),
    );

    foreach ($nonBoolValues as $value) {
        assertFalseValue(
            EnvironmentGuard::matchesIsTest($value, 'live'),
            'non-bool is_test value must fail closed for live.'
        );
        assertFalseValue(
            EnvironmentGuard::matchesIsTest($value, 'sandbox'),
            'non-bool is_test value must fail closed for sandbox.'
        );
    }

    foreach (array(null, '', '   ', 'test', 'production', 0, 1, array()) as $invalidEnv) {
        assertFalseValue(
            EnvironmentGuard::matchesIsTest(true, $invalidEnv),
            'is_test=true must fail closed for invalid environment.'
        );
        assertFalseValue(
            EnvironmentGuard::matchesIsTest(false, $invalidEnv),
            'is_test=false must fail closed for invalid environment.'
        );
    }
}

function test_environment_guard_formats_mismatch_note_with_invoice_and_environments()
{
    $sandboxInLive = EnvironmentGuard::mismatchNote('inv_123', 'sandbox', 'live');
    assertTrueValue($sandboxInLive !== '', 'mismatchNote must return a non-empty string.');
    assertTrueValue(strpos($sandboxInLive, 'inv_123') !== false, 'mismatchNote must include invoice id.');
    assertTrueValue(strpos($sandboxInLive, 'sandbox') !== false, 'mismatchNote must include attempt environment.');
    assertTrueValue(strpos($sandboxInLive, 'live') !== false, 'mismatchNote must include active environment.');

    $normalizedNote = EnvironmentGuard::mismatchNote(' inv_456 ', ' LIVE ', "\tSandbox\n");
    assertTrueValue(strpos($normalizedNote, 'inv_456') !== false, 'mismatchNote must include trimmed invoice id.');
    assertTrueValue(strpos($normalizedNote, 'live') !== false, 'mismatchNote must include normalized attempt environment.');
    assertTrueValue(strpos($normalizedNote, 'sandbox') !== false, 'mismatchNote must include normalized active environment.');

    $disconnectedNull = EnvironmentGuard::mismatchNote('inv_789', 'sandbox', null);
    assertTrueValue(strpos($disconnectedNull, 'inv_789') !== false, 'disconnected note must include invoice id.');
    assertTrueValue(strpos($disconnectedNull, 'sandbox') !== false, 'disconnected note must include attempt environment.');
    assertTrueValue(strpos($disconnectedNull, 'disconnected') !== false, 'null active environment must format as disconnected.');

    $disconnectedEmpty = EnvironmentGuard::mismatchNote('inv_790', 'live', '');
    assertTrueValue(strpos($disconnectedEmpty, 'inv_790') !== false, 'empty active note must include invoice id.');
    assertTrueValue(strpos($disconnectedEmpty, 'live') !== false, 'empty active note must include attempt environment.');
    assertTrueValue(strpos($disconnectedEmpty, 'disconnected') !== false, 'empty active environment must format as disconnected.');

    $unknownAttempt = EnvironmentGuard::mismatchNote('inv_999', 'test', 'live');
    assertTrueValue(strpos($unknownAttempt, 'inv_999') !== false, 'unknown attempt note must include invoice id.');
    assertTrueValue(strpos($unknownAttempt, 'unknown') !== false, 'invalid attempt environment must format as unknown.');
    assertTrueValue(strpos($unknownAttempt, 'live') !== false, 'unknown attempt note must include active environment.');

    $allInvalid = EnvironmentGuard::mismatchNote(null, null, array());
    assertTrueValue($allInvalid !== '', 'mismatchNote with invalid inputs must still return a non-empty string.');
    assertTrueValue(strpos($allInvalid, 'unknown') !== false, 'null attempt environment must format as unknown.');
    assertTrueValue(strpos($allInvalid, 'disconnected') !== false, 'non-string active environment must format as disconnected.');
}
