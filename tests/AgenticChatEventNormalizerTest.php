<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/. */

/**
 * Standalone tests for AgenticChatEventNormalizer RUN_FINISHED interrupt
 * parsing across the legacy top-level `interrupt[]` shape and the newer
 * `outcome.interrupts` envelope (agent-framework-ag-ui 1.8+).
 *
 * No bootstrap, no database.
 *
 * Run: php tests/AgenticChatEventNormalizerTest.php
 */

define('AGENTIC_CHAT_SLOT_MEDIATOR', 'mediator');

require_once dirname(__DIR__) . '/server/service/AgenticChatEventNormalizer.php';

$failures = 0;

function assert_true($cond, $message)
{
    global $failures;
    if ($cond) {
        echo "OK  $message\n";
        return;
    }
    $failures++;
    echo "FAIL  $message\n";
}

function assert_eq($actual, $expected, $message)
{
    assert_true($actual === $expected, $message . ' (got ' . var_export($actual, true) . ')');
}

$slotMap = [
    'mediator' => 'mediator',
    'persona_1' => 'lea',
    'persona_2' => 'anja',
    'persona_3' => 'elias',
];

$normalizer = new AgenticChatEventNormalizer();

/* ---------- Legacy top-level interrupt[] ---------- */

$legacy = $normalizer->normalizeEvent([
    'type' => 'RUN_FINISHED',
    'threadId' => 't1',
    'runId' => 'r1',
    'interrupt' => [[
        'id' => 'int-legacy-1',
        'value' => [
            'request_type' => 'handoff_input',
            'source_executor_id' => 'persona_1_teacher',
            'agent_response' => [
                'author_name' => 'persona_1_teacher',
                'messages' => [[
                    'role' => 'assistant',
                    'author_name' => 'persona_1_teacher',
                    'contents' => [['type' => 'text', 'text' => 'Legacy prompt?']],
                ]],
            ],
        ],
    ]],
], $slotMap);

assert_eq($legacy['outcome']['type'] ?? null, 'interrupt', 'legacy RUN_FINISHED becomes outcome.interrupt');
assert_eq(count($legacy['outcome']['interrupts'] ?? []), 1, 'legacy yields one interrupt');
assert_eq($legacy['outcome']['interrupts'][0]['interruptId'] ?? null, 'int-legacy-1', 'legacy interruptId preserved');
assert_eq($legacy['outcome']['interrupts'][0]['authorPersonaKey'] ?? null, 'lea', 'legacy persona key from executor');

/* ---------- New outcome.interrupts (no top-level interrupt) ---------- */

$newFormat = $normalizer->normalizeEvent([
    'type' => 'RUN_FINISHED',
    'threadId' => 't2',
    'runId' => 'r2',
    'outcome' => [
        'type' => 'interrupt',
        'interrupts' => [[
            'id' => 'int-new-1',
            'reason' => 'input_required',
            'responseSchema' => ['type' => 'object'],
            'metadata' => [
                'agent_framework' => [
                    'source_executor_id' => 'persona_1_teacher',
                    'request_type' => 'handoff_input',
                    'data' => [
                        'agent_response' => [
                            'author_name' => 'persona_1_teacher',
                            'messages' => [[
                                'role' => 'assistant',
                                'author_name' => 'persona_1_teacher',
                                'contents' => [['type' => 'text', 'text' => 'New-format prompt?']],
                            ]],
                        ],
                    ],
                ],
            ],
        ]],
    ],
], $slotMap);

assert_eq($newFormat['outcome']['type'] ?? null, 'interrupt', 'new outcome.interrupts stays interrupt (not complete)');
assert_eq(count($newFormat['outcome']['interrupts'] ?? []), 1, 'new format yields one interrupt');
assert_eq($newFormat['outcome']['interrupts'][0]['interruptId'] ?? null, 'int-new-1', 'new interruptId preserved');
assert_eq($newFormat['outcome']['interrupts'][0]['reason'] ?? null, 'input_required', 'new top-level reason kept');
assert_eq($newFormat['outcome']['interrupts'][0]['authorPersonaKey'] ?? null, 'lea', 'new format persona from agent_framework');
assert_eq($newFormat['outcome']['interrupts'][0]['message'] ?? null, 'New-format prompt?', 'new format message from agent_response');
assert_true(isset($newFormat['interrupts'][0]), 'canonical interrupts alias set for new format');

/* ---------- Complete finish (no interrupts) ---------- */

$complete = $normalizer->normalizeEvent([
    'type' => 'RUN_FINISHED',
    'threadId' => 't3',
    'runId' => 'r3',
    'outcome' => ['type' => 'complete'],
], $slotMap);

assert_eq($complete['outcome']['type'] ?? null, 'complete', 'complete outcome stays complete');
assert_true(!isset($complete['interrupts']), 'complete has no interrupts alias');

/* ---------- Unknown event types must not throw ---------- */

$reasoning = $normalizer->normalizeEvent([
    'type' => 'REASONING_MESSAGE_CONTENT',
    'delta' => 'thinking…',
    'message_id' => 'm-reason-1',
], $slotMap);

assert_eq($reasoning['type'] ?? null, 'REASONING_MESSAGE_CONTENT', 'unknown REASONING_* types pass through');
assert_eq($reasoning['messageId'] ?? null, 'm-reason-1', 'unknown types still get camelCase ids');

$usage = $normalizer->normalizeEvent([
    'type' => 'CUSTOM',
    'name' => 'usage',
    'value' => ['total_tokens' => 42],
], $slotMap);

assert_eq($usage['type'] ?? null, 'CUSTOM', 'CUSTOM usage event passes through');

if ($failures > 0) {
    echo "\n$failures failure(s)\n";
    exit(1);
}

echo "\nAll tests passed.\n";
exit(0);
