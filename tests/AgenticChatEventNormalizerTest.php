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

/* ---------- Who is writing: only a handoff or text changes the speaker ---------- */

// Direct handoff mode as the FoResTCHAT backend streams it: Elias writes and
// hands off to Lea; the backend relays Elias's message to all agents, so Lea
// and Anja get steps (Anja's is silent) before Lea's text.
$h = new AgenticChatEventNormalizer();
$seq = [];
foreach ([
    ['type' => 'STEP_STARTED', 'step_name' => 'persona_3_teacher'],                                   // 0
    ['type' => 'TEXT_MESSAGE_START', 'message_id' => 'm1', 'role' => 'assistant'],                     // 1
    ['type' => 'TOOL_CALL_START', 'tool_call_id' => 'c1', 'tool_call_name' => 'handoff_to_persona_1_teacher'], // 2
    ['type' => 'TOOL_CALL_END', 'tool_call_id' => 'c1'],                                              // 3
    ['type' => 'TOOL_CALL_RESULT', 'tool_call_id' => 'c1', 'content' => 'ok'],                         // 4
    ['type' => 'STEP_STARTED', 'step_name' => 'persona_1_teacher'],                                   // 5
    ['type' => 'STEP_STARTED', 'step_name' => 'persona_2_teacher'],                                   // 6 silent relay
    ['type' => 'ACTIVITY_SNAPSHOT', 'content' => ['executor_id' => 'persona_2_teacher', 'status' => 'in_progress']], // 7
    ['type' => 'TEXT_MESSAGE_START', 'message_id' => 'm2', 'role' => 'assistant'],                     // 8
    ['type' => 'CUSTOM', 'name' => 'handoff_sent', 'value' => ['source' => 'persona_1_teacher', 'target' => 'group_chat_mediator']], // 9
    ['type' => 'STEP_STARTED', 'step_name' => 'persona_2_teacher'],                                   // 10
    ['type' => 'TEXT_MESSAGE_START', 'message_id' => 'm3', 'role' => 'assistant'],                     // 11
] as $event) {
    $seq[] = $h->normalizeEvent($event, $slotMap);
}

assert_true(!isset($seq[0]['authorPersonaKey']) && !isset($seq[0]['nextSpeakerPersonaKey']),
    'STEP_STARTED names no speaker');
assert_eq($seq[1]['authorPersonaKey'] ?? null, 'elias', 'text before any handoff is attributed to the step executor');
assert_eq($seq[3]['authorPersonaKey'] ?? null, 'elias', 'the handoff TOOL_CALL_END still belongs to Elias');
assert_true(!isset($seq[2]['nextSpeakerPersonaKey']) && !isset($seq[3]['nextSpeakerPersonaKey']),
    'the handoff call itself does not switch the speaker yet');
assert_eq($seq[4]['nextSpeakerPersonaKey'] ?? null, 'lea', 'the handoff tool result names the next speaker');
assert_eq($seq[4]['authorPersonaKey'] ?? null, 'elias', 'the tool result itself still belongs to Elias');
assert_true(!isset($seq[6]['authorPersonaKey']) && !isset($seq[7]['authorPersonaKey']),
    'a silent relay step / snapshot names no speaker');
assert_eq($seq[8]['authorPersonaKey'] ?? null, 'lea', 'text after the handoff is Lea, despite the relay steps of Anja');
assert_eq($seq[9]['nextSpeakerPersonaKey'] ?? null, 'mediator', 'handoff_sent (hand-back) names the mediator');
assert_eq($seq[11]['authorPersonaKey'] ?? null, 'mediator', 'text after the hand-back is the mediator, despite another relay step');

// handoff_sent to an unknown target and a foreign tool result change nothing.
$u = new AgenticChatEventNormalizer();
$a = $u->normalizeEvent(['type' => 'CUSTOM', 'name' => 'handoff_sent', 'value' => ['target' => 'someone_else']], $slotMap);
$b = $u->normalizeEvent(['type' => 'TOOL_CALL_RESULT', 'tool_call_id' => 'x9', 'content' => 'ok'], $slotMap);
assert_true(!isset($a['nextSpeakerPersonaKey']) && !isset($b['nextSpeakerPersonaKey']),
    'unknown handoff targets and other tool results name no next speaker');

if ($failures > 0) {
    echo "\n$failures failure(s)\n";
    exit(1);
}

echo "\nAll tests passed.\n";
exit(0);
