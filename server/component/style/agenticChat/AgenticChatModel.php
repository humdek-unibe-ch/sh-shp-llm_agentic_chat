<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/. */
?>
<?php
require_once __DIR__ . "/../../../../../../component/style/StyleModel.php";
require_once __DIR__ . "/../../../service/AgenticChatService.php";
require_once __DIR__ . "/../../../../../sh-shp-llm/server/service/LlmErrorReporter.php";

/**
 * Model for the `agenticChat` CMS style.
 *
 * Responsibilities:
 *   - Read section-level configuration from the StyleModel field cache.
 *   - Compose the React `data-config` payload consumed by the AG-UI
 *     chat surface (see `tpl/agentic_chat_main.php`).
 *   - Expose helper accessors used by both the controller and the
 *     view (section id, configured personas, speech-to-text settings).
 *
 * Section-level fields read by this model
 * ---------------------------------------
 *  agentic_chat_personas_to_use (agentic-chat-personas-select, internal)
 *      Ordered CSV of persona keys (subset of the global persona library
 *      defined on the admin page sh_module_llm_agentic_chat). When empty
 *      every enabled persona from the global library is used, in library
 *      order. Rendered in the CMS by the
 *      `AgenticChatHooks::outputFieldPersonasSelect*` hooks as a
 *      Bootstrap multi-select; the resolved order follows the global
 *      library order.
 *  agentic_chat_use_group_chat_mediator (checkbox, internal)
 *      Whether the backend builds a group-chat mediator for this
 *      section's threads. Defaults to enabled.
 *  agentic_chat_auto_start (checkbox, internal)
 *      Send the AG-UI kickoff token as soon as the section opens.
 *  agentic_chat_show_persona_strip (checkbox, internal)
 *      Render the strip with active/visited persona avatars.
 *  agentic_chat_show_run_status (checkbox, internal)
 *      Render the run-status badge in the chat header.
 *  agentic_chat_show_new_thread_button (checkbox, internal)
 *      Offer a "start a new thread" button once a conversation is
 *      complete. Disable to keep a finished conversation visible but
 *      locked (read-only, no new thread). Defaults to enabled.
 *  agentic_chat_show_end_chat_button (checkbox, internal)
 *      Offer an End chat button once the participant has replied. It
 *      closes the thread like the case-complete marker does. Defaults
 *      to disabled.
 *  memory_rule_ids (select-llm-memory-rules, internal, sh-shp-llm field)
 *      Memory rules that run when a thread ends. Empty = no memory update.
 *  enable_speech_to_text (checkbox, internal)
 *      Enable the microphone button + Whisper transcription pipeline.
 *      Field declared by `sh-shp-llm` and linked into agenticChat.
 *  speech_to_text_model (select-audio-model, internal)
 *      Whisper model identifier used for transcription. Field declared
 *      by `sh-shp-llm` and linked into agenticChat.
 *  agentic_chat_title / agentic_chat_description / agentic_chat_*_label
 *      Translatable user-visible strings shown in the chat surface.
 *
 * Module / reflection text injected into AG-UI threads as `module_content`
 * resolves section-first: the translatable section field
 * `agentic_chat_context` overrides the global `agentic_chat_default_module`
 * from the admin page when set (see `getModuleContent()`).
 *
 * @package LLM Agentic Chat Plugin
 * @since   v1.0.0
 */
class AgenticChatModel extends StyleModel
{
    /** @var int|null Authenticated user id (from session). */
    private $userId;

    /** @var AgenticChatService High-level orchestrator (config, personas, threads). */
    private $agenticService;

    /* =========================================================================
     * CONSTRUCTOR
     * ========================================================================= */

    /**
     * @param object $services       SelfHelp services container.
     * @param int    $id             Section id of the agenticChat component.
     * @param array  $params         GET parameters.
     * @param int    $id_page        Parent page id.
     * @param array  $entry_record   Entry record data.
     */
    public function __construct($services, $id, $params = array(), $id_page = -1, $entry_record = array())
    {
        parent::__construct($services, $id, $params, $id_page, $entry_record);
        $this->userId = $_SESSION['id_user'] ?? null;
        $this->agenticService = new AgenticChatService($services);
    }

    /* =========================================================================
     * BASIC ACCESSORS
     * ========================================================================= */

    /** @return int|null Authenticated user id. */
    public function getUserId()
    {
        return $this->userId;
    }

    /** @return int CMS section id of the current chat instance. */
    public function getSectionId()
    {
        return $this->section_id;
    }

    /** @return AgenticChatService Shared orchestrator (used by the controller). */
    public function getAgenticService()
    {
        return $this->agenticService;
    }

    /* =========================================================================
     * BEHAVIOUR FLAGS
     * ========================================================================= */

    /** @return bool Auto-start the conversation when the section opens. */
    public function isAutoStartEnabled()
    {
        return $this->get_db_field('agentic_chat_auto_start', '1') === '1';
    }

    /** @return bool Show the CMS debug panel for this style instance. */
    public function isDebugVisible()
    {
        return $this->get_db_field('debug', '0') === '1';
    }

    /** @return bool Show the persona avatars strip above messages. */
    public function isPersonaStripVisible()
    {
        return $this->get_db_field('agentic_chat_show_persona_strip', '1') === '1';
    }

    /** @return bool Show the run-status badge in the header. */
    public function isRunStatusVisible()
    {
        return $this->get_db_field('agentic_chat_show_run_status', '1') === '1';
    }

    /**
     * Whether the "start a new thread" button is offered to the user once
     * the conversation is complete (closed). When disabled, a finished
     * conversation stays visible read-only with no way to start a new one.
     * Defaults to enabled.
     *
     * @return bool
     */
    public function isNewThreadButtonEnabled()
    {
        return $this->get_db_field('agentic_chat_show_new_thread_button', '1') === '1';
    }

    /** @return bool Offer the End chat button once the participant has replied. */
    public function isEndChatButtonEnabled()
    {
        return $this->get_db_field('agentic_chat_show_end_chat_button', '0') === '1';
    }

    /**
     * Memory rules that run when a thread of this section ends
     * (sh-shp-llm field `memory_rule_ids`, comma-separated rule ids).
     *
     * @return int[]
     */
    public function getMemoryRuleIds()
    {
        $raw = $this->get_db_field(LLM_MEMORY_FIELD_RULE_IDS, '');
        if (empty($raw)) {
            return [];
        }
        return array_values(array_filter(array_map('intval', explode(',', $raw))));
    }

    /**
     * Whether the backend should build a group-chat mediator for this
     * section's threads. Defaults to enabled.
     *
     * @return bool
     */
    public function isGroupChatMediatorEnabled()
    {
        $default = AGENTIC_CHAT_DEFAULT_USE_MEDIATOR ? '1' : '0';
        return $this->get_db_field('agentic_chat_use_group_chat_mediator', $default) === '1';
    }

    /* =========================================================================
     * SPEECH-TO-TEXT
     * ========================================================================= */

    /**
     * Whether the microphone button should appear in the input toolbar.
     * Requires both the feature flag and a configured Whisper model.
     *
     * @return bool
     */
    public function isSpeechToTextEnabled()
    {
        return $this->get_db_field('enable_speech_to_text', '0') === '1'
            && $this->getSpeechToTextModel() !== '';
    }

    /** @return string Whisper model identifier (empty when unset). */
    public function getSpeechToTextModel()
    {
        return trim((string) $this->get_db_field('speech_to_text_model', ''));
    }

    /* =========================================================================
     * PERSONAS
     *
     * Personas are configured globally on the admin page
     * sh_module_llm_agentic_chat. Sections only choose which subset of
     * them to use through agentic_chat_personas_to_use.
     * ========================================================================= */

    /**
     * Return the section's curated persona-key whitelist.
     *
     * Storage format: the CMS persona multi-select posts each option
     * separately (`fields[name][lang][gender][content][]`). The core
     * `CmsUpdateController` then `implode(',', …)`s the array into a
     * CSV string before persistence (e.g. `ms_rivera,mr_okafor,ms_chen`).
     * For backward compatibility we also accept the legacy JSON array
     * format (`["ms_rivera","mr_okafor"]`) and pre-decoded
     * arrays from `get_db_field`.
     *
     * @return array<int, string> Persona keys (deduplicated, in selection order).
     */
    public function getSelectedPersonaKeys()
    {
        $raw = $this->get_db_field('agentic_chat_personas_to_use', '');

        if (is_array($raw)) {
            $decoded = $raw;
        } else {
            $rawString = trim((string) $raw);
            if ($rawString === '') {
                return [];
            }
            $decoded = json_decode($rawString, true);
            if (!is_array($decoded)) {
                $decoded = explode(',', $rawString);
            }
        }

        $keys = [];
        foreach ($decoded as $key) {
            if (!is_scalar($key)) {
                continue;
            }
            $key = trim((string) $key);
            if ($key === '' || in_array($key, $keys, true)) {
                continue;
            }
            $keys[] = $key;
        }
        return $keys;
    }

    /**
     * Return the personas the React UI should render in the strip /
     * message bubbles. This is the resolved, ORDERED set the section
     * uses (its curated selection in order, or every enabled global
     * persona). The fixed mediator descriptor is prepended (when the
     * section enables the mediator) so the chat surface can render its
     * avatar/name.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getActivePersonas()
    {
        $personas = [];
        if ($this->isGroupChatMediatorEnabled()) {
            $personas[] = AGENTIC_CHAT_MEDIATOR_PERSONA;
        }
        foreach ($this->getResolvedPersonas() as $persona) {
            $personas[] = $persona;
        }
        return $personas;
    }

    /**
     * Resolve the ordered persona list this section sends to the
     * backend: the section's curated selection (in order) or every
     * enabled global persona when nothing was curated.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getResolvedPersonas()
    {
        $globalPersonas = $this->agenticService->getGlobalConfig()['personas'];
        $selectedKeys = $this->getSelectedPersonaKeys();
        return $this->agenticService
            ->getPersonaService()
            ->resolvePersonas($globalPersonas, $selectedKeys);
    }

    /**
     * Build the participant map (backend slot -> persona key) for this
     * section: `mediator` -> mediator key, `persona_1` -> first persona
     * key, `persona_2` -> second, etc.
     *
     * @return array<string, string>
     */
    public function buildParticipantMap()
    {
        return $this->agenticService
            ->getPersonaService()
            ->buildParticipantMap($this->getResolvedPersonas());
    }

    /* =========================================================================
     * MODULE CONTENT
     * ========================================================================= */

    /**
     * Module / reflection text injected into every AG-UI thread for this
     * section as `module_content`.
     *
     * Resolution order (first non-empty wins):
     *   1. Section-level `agentic_chat_context` (translatable `llm_prompt`
     *      field, like the LLM plugin's `conversation_context`: sent as
     *      written, versioned in Prompt Lab).
     *   2. Global `agentic_chat_default_module` from the admin page
     *      (`sh_module_llm_agentic_chat`), used as a shared fallback.
     *
     * Variable interpolation (`{{field_name}}`) is applied by the
     * StyleModel base class before the value is returned here, so
     * authors can reference data sources the same way they do in the
     * LLM plugin's chat style.
     *
     * @return string
     */
    public function getModuleContent()
    {
        $sectionContext = trim((string) $this->get_db_field(AGENTIC_CHAT_FIELD_CONTEXT, ''));
        if ($sectionContext !== '') {
            return $sectionContext;
        }
        return (string) $this->agenticService->getGlobalConfig()['default_module'];
    }

    /**
     * @return int|null This section's id when getModuleContent() is its own
     *                  `agentic_chat_context`, null when the global default is used.
     */
    public function getModuleSectionId()
    {
        return trim((string) $this->get_db_field(AGENTIC_CHAT_FIELD_CONTEXT, '')) !== ''
            ? (int) $this->section_id
            : null;
    }

    /* =========================================================================
     * REACT CONFIG
     * ========================================================================= */

    /**
     * Build the JSON shape consumed by the React chat through `data-config`.
     *
     * @return array<string, mixed>
     */
    public function getReactConfig()
    {
        $globalConfig = $this->agenticService->getGlobalConfig();

        return [
            'userId'             => $this->userId,
            'sectionId'          => $this->section_id,
            'baseUrl'            => $this->getControllerUrl(),
            'controllerUrl'      => $this->getControllerUrl(),
            'pluginVersion'      => LLM_AGENTIC_CHAT_PLUGIN_VERSION,
            'autoStart'          => $this->isAutoStartEnabled(),
            'autoStartToken'     => AGENTIC_CHAT_AUTO_START_TOKEN,
            'caseCompleteMarker' => AGENTIC_CHAT_CASE_COMPLETE_MARKER,
            'showDebug'          => $this->isDebugVisible(),
            'showPersonaStrip'   => $this->isPersonaStripVisible(),
            'showRunStatus'      => $this->isRunStatusVisible(),
            'showNewThreadButton' => $this->isNewThreadButtonEnabled(),
            'showEndChatButton'  => $this->isEndChatButtonEnabled(),
            // `personas` includes the mediator (when enabled) at index 0
            // followed by the resolved persona list in order, so the chat
            // UI can look any speaker up by key in a single array.
            'personas'             => $this->getActivePersonas(),
            // Participant map: backend slot -> persona key, used to
            // attribute streamed messages (mediator, persona_1, …).
            'personaSlotMap'       => $this->buildParticipantMap(),
            'mediator'             => AGENTIC_CHAT_MEDIATOR_PERSONA,
            'useGroupChatMediator' => $this->isGroupChatMediatorEnabled(),
            'enableSpeechToText' => $this->isSpeechToTextEnabled(),
            'speechToTextModel'  => $this->getSpeechToTextModel(),
            'labels'             => $this->getLabels(),
            // Participant locale (e.g. "de-CH") for message times; the browser's own
            // language can differ from the SelfHelp language.
            'locale'             => str_replace('_', '-', (string) ($_SESSION['user_language_locale'] ?? '')),
            'backendInfo'        => [
                'baseUrl'     => $globalConfig['backend_url'],
                'reflectPath' => $globalConfig['reflect_path'],
            ],
        ];
    }

    /**
     * Build the translatable labels passed to the React UI.
     *
     * @return array<string, string>
     */
    private function getLabels()
    {
        // `text` fields are stored HTML-escaped (CmsModel::secure_field_content). React
        // prints them as text, so they are decoded here, where they leave PHP as JSON
        // (as core InputView / SelectView do for their mobile output).
        $text = function ($name, $default) {
            return htmlspecialchars_decode((string) $this->get_db_field($name, $default), ENT_QUOTES | ENT_HTML401);
        };
        return [
            'title'             => $text('agentic_chat_title', ''),
            'description'       => (string) $this->get_db_field('agentic_chat_description', ''),
            'placeholder'       => $text('agentic_chat_message_placeholder', 'Type your message here...'),
            'sendLabel'         => $text('agentic_chat_send_label', 'Send'),
            'startLabel'        => $text('agentic_chat_start_label', 'Start conversation'),
            'resetLabel'        => $text('agentic_chat_reset_label', 'Start a new thread'),
            'endChatLabel'      => $text('agentic_chat_end_chat_label', 'End chat'),
            'endChatConfirm'    => $text('agentic_chat_end_chat_confirm', 'Do you want to end this conversation? You cannot reply afterwards.'),
            'completionMessage' => (string) $this->get_db_field('agentic_chat_completion_message', ''),
            'loadingText'       => $text('agentic_chat_loading_text', 'Connecting to backend…'),
            'statusIdle'        => $text('agentic_chat_status_idle_label', 'Ready'),
            'statusRunning'     => $text('agentic_chat_status_running_label', 'Thinking…'),
            'statusComplete'    => $text('agentic_chat_status_complete_label', 'Case complete'),
            'statusError'       => $text('agentic_chat_status_error_label', 'Error'),
            // v1.2.0: status texts that were hard-coded in English; {name} = persona name
            'statusTyping'      => $text('agentic_chat_status_typing_label', '{name} is typing…'),
            'statusHandoff'     => $text('agentic_chat_status_handoff_label', 'Handing off to {name}'),
            'statusResponding'  => $text('agentic_chat_status_responding_label', 'Responding…'),
            'interruptLabel'    => $text('agentic_chat_interrupt_label', 'Reply to continue'),
            'newMessagesLabel'  => $text('agentic_chat_new_messages_label', 'New messages'),
            // v1.2.0: message input and reply card texts; {index}/{total} = card position
            'voiceStart'        => $text('agentic_chat_voice_start_label', 'Start voice input'),
            'voiceStop'         => $text('agentic_chat_voice_stop_label', 'Stop recording'),
            'voiceTranscribing' => $text('agentic_chat_voice_transcribing_label', 'Transcribing…'),
            'voiceError'        => $text('agentic_chat_voice_error_label', 'Voice input did not work. Please try again or type your message.'),
            'voiceDenied'       => $text('agentic_chat_voice_denied_label', 'Microphone access denied. Please allow microphone access in your browser settings.'),
            'clearLabel'        => $text('agentic_chat_clear_label', 'Clear message'),
            'dismissLabel'      => $text('agentic_chat_dismiss_label', 'Dismiss'),
            'interruptCounter'  => $text('agentic_chat_interrupt_counter_label', '{index} of {total}'),
            // Global LLM unavailable message of sh-shp-llm (participant language)
            'errorMessage'      => LlmErrorReporter::userMessage($this->db),
        ];
    }

    /**
     * Same-origin URL the React chat uses to call this section's controller.
     *
     * The controller validates the `section_id` query param on every call so
     * multiple agenticChat instances coexist on the same page.
     *
     * @return string
     */
    private function getControllerUrl()
    {
        $requestUri = $_SERVER['REQUEST_URI'] ?? '';
        if ($requestUri === '') {
            return '';
        }

        $parts = parse_url($requestUri);
        if (!is_array($parts)) {
            return $requestUri;
        }

        $params = [];
        if (!empty($parts['query'])) {
            parse_str($parts['query'], $params);
            unset($params['action'], $params['section_id']);
        }

        $url = $parts['path'] ?? '';
        if (!empty($params)) {
            $url .= '?' . http_build_query($params);
        }
        return $url;
    }

    /* =========================================================================
     * AJAX DATA SLICES (mirrors LlmChatModel::return_data)
     * ========================================================================= */

    /**
     * Output a JSON slice from the interpolation cache and exit.
     *
     * @param string $key Key inside `interpolation_data['data_config_retrieved']`.
     * @return never
     */
    public function return_data($key)
    {
        $result = [];
        if (isset($this->interpolation_data['data_config_retrieved'][$key])) {
            $result = $this->interpolation_data['data_config_retrieved'][$key];
        }
        header('Content-Type: application/json');
        echo json_encode($result);
        if (function_exists('uopz_allow_exit')) {
            uopz_allow_exit(true);
        }
        exit(0);
    }
}
