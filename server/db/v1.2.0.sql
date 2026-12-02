-- =============================================================================
-- LLM Agentic Chat Plugin - v1.2.0 (WIP)
--
-- Requires: sh-shp-llm v1.12.0 (the LLM unavailable message `llm_error_message`
-- shown when the backend fails) and this plugin's v1.1.0.sql.
--
-- This migration:
--   1. Adds translatable status texts of the agenticChat style that were
--      hard-coded in English: the typing status ("{name} is typing…"), the
--      handoff status ("Handing off to {name}"), the screen-reader text of the
--      typing indicator ("Responding…"), the title of the reply card
--      ("Reply to continue") and the "New messages" button. `{name}` is
--      replaced by the persona name.
--   2. Adds translatable texts of the message input and the reply card that
--      were hard-coded in English: the voice input button (start, stop,
--      transcribing), the voice input errors, "Clear message", "Dismiss" and
--      the reply card counter ("{index} of {total}").
--   3. Bumps the plugin version LAST.
--
-- NOTE: fields and styles are cached - clear the SelfHelp cache
-- (Admin > Cache > clear all) after running this migration.
-- =============================================================================

START TRANSACTION;

-- -----------------------------------------------------------------------------
-- 1) Status texts
-- -----------------------------------------------------------------------------
INSERT IGNORE INTO `fields` (`id`, `name`, `id_type`, `display`) VALUES
(NULL, 'agentic_chat_status_typing_label',     get_field_type_id('text'), '1'),
(NULL, 'agentic_chat_status_handoff_label',    get_field_type_id('text'), '1'),
(NULL, 'agentic_chat_status_responding_label', get_field_type_id('text'), '1'),
(NULL, 'agentic_chat_interrupt_label',         get_field_type_id('text'), '1'),
(NULL, 'agentic_chat_new_messages_label',      get_field_type_id('text'), '1');

INSERT IGNORE INTO `styles_fields` (`id_styles`, `id_fields`, `default_value`, `help`) VALUES
(get_style_id('agenticChat'), get_field_id('agentic_chat_status_typing_label'),     '{name} is typing…',     'Status while a persona writes. {name} is the persona name, e.g. "{name} schreibt…".'),
(get_style_id('agenticChat'), get_field_id('agentic_chat_status_handoff_label'),    'Handing off to {name}', 'Status while the mediator hands the conversation to a persona. {name} is the persona name, e.g. "Übergabe an {name}".'),
(get_style_id('agenticChat'), get_field_id('agentic_chat_status_responding_label'), 'Responding…',           'Screen-reader text of the typing indicator when the persona is not known yet.'),
(get_style_id('agenticChat'), get_field_id('agentic_chat_interrupt_label'),         'Reply to continue',     'Title of the card shown when a persona waits for the participant''s reply.'),
(get_style_id('agenticChat'), get_field_id('agentic_chat_new_messages_label'),      'New messages',          'Button that scrolls down to new messages below the visible part of the chat.');

-- -----------------------------------------------------------------------------
-- 2) Message input and reply card texts
-- -----------------------------------------------------------------------------
INSERT IGNORE INTO `fields` (`id`, `name`, `id_type`, `display`) VALUES
(NULL, 'agentic_chat_voice_start_label',        get_field_type_id('text'), '1'),
(NULL, 'agentic_chat_voice_stop_label',         get_field_type_id('text'), '1'),
(NULL, 'agentic_chat_voice_transcribing_label', get_field_type_id('text'), '1'),
(NULL, 'agentic_chat_voice_error_label',        get_field_type_id('text'), '1'),
(NULL, 'agentic_chat_voice_denied_label',       get_field_type_id('text'), '1'),
(NULL, 'agentic_chat_clear_label',              get_field_type_id('text'), '1'),
(NULL, 'agentic_chat_dismiss_label',            get_field_type_id('text'), '1'),
(NULL, 'agentic_chat_interrupt_counter_label',  get_field_type_id('text'), '1');

INSERT IGNORE INTO `styles_fields` (`id_styles`, `id_fields`, `default_value`, `help`) VALUES
(get_style_id('agenticChat'), get_field_id('agentic_chat_voice_start_label'),        'Start voice input',  'Tooltip of the microphone button (voice input on).'),
(get_style_id('agenticChat'), get_field_id('agentic_chat_voice_stop_label'),         'Stop recording',     'Tooltip of the microphone button while recording.'),
(get_style_id('agenticChat'), get_field_id('agentic_chat_voice_transcribing_label'), 'Transcribing…',      'Tooltip of the microphone button while the recording is turned into text.'),
(get_style_id('agenticChat'), get_field_id('agentic_chat_voice_error_label'),        'Voice input did not work. Please try again or type your message.', 'Shown above the input when no text could be made from the recording (nothing recorded, no speech, transcription failed).'),
(get_style_id('agenticChat'), get_field_id('agentic_chat_voice_denied_label'),       'Microphone access denied. Please allow microphone access in your browser settings.', 'Shown above the input when the browser does not allow the microphone.'),
(get_style_id('agenticChat'), get_field_id('agentic_chat_clear_label'),              'Clear message',      'Tooltip of the button that empties the input.'),
(get_style_id('agenticChat'), get_field_id('agentic_chat_dismiss_label'),            'Dismiss',            'Screen-reader text of the button that closes a voice input message.'),
(get_style_id('agenticChat'), get_field_id('agentic_chat_interrupt_counter_label'),  '{index} of {total}', 'Counter on the reply card when several personas wait for a reply, e.g. "{index} von {total}".');

-- -----------------------------------------------------------------------------
-- 3) Version bump last
-- -----------------------------------------------------------------------------
UPDATE `plugins` SET `version` = 'v1.2.0' WHERE `name` = 'llm_agentic_chat';

COMMIT;
