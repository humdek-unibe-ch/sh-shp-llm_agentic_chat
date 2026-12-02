/**
 * AgenticChatApp — top-level chat surface.
 *
 * Wires the AG-UI hooks together and delegates rendering to ChatShell.
 *
 * Responsibilities:
 *   1. Resolve the active thread on mount via `get_thread`.
 *   2. Decide whether to fire the auto-start kickoff (`__auto_start__`):
 *      it must NOT fire on every page refresh, only when the section is
 *      genuinely fresh (no persisted messages) AND no HITL interrupt is
 *      already waiting for the user's reply on the server.
 *   3. Decide whether the next user message starts a new run or resumes
 *      a paused one. AG-UI requires resume payloads to carry the user
 *      response inside `resume.interrupts[].value`, NOT in `messages[]`.
 *   4. Forward AG-UI events to the `useMessages`, `usePendingInterrupts`
 *      and `useRunStatus` hooks. Streaming bubbles in MessageList come
 *      from `useMessages.inFlight`; final assistant text is committed
 *      to `useMessages.messages` on TEXT_MESSAGE_END.
 *
 * @module components/chat/AgenticChatApp
 */
import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';

import type { AgenticChatConfig, AgUiEvent, PendingInterrupt, ResumeEntry } from '../../types';
import { createChatApi } from '../../utils/api';
import { isCaseCompleteText } from '../../utils/ag-ui-events';
import { showConfirm } from '../../utils/confirm';
import { useAgenticThread } from '../../hooks/useAgenticThread';
import { useAgUiStream } from '../../hooks/useAgUiStream';
import { useMessages } from '../../hooks/useMessages';
import { usePendingInterrupts } from '../../hooks/usePendingInterrupts';
import { useRunStatus } from '../../hooks/useRunStatus';
import { ChatShell } from './ChatShell';

const MAX_DEBUG_EVENTS = 200;

/** Escape plain text for the HTML content of the jquery-confirm dialog. */
function escapeHtml(text: string): string {
  return text.replace(/[&<>"']/g, (c) => (
    { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c] as string
  ));
}

export interface AgenticChatAppProps {
  config: AgenticChatConfig;
}

export const AgenticChatApp: React.FC<AgenticChatAppProps> = ({ config }) => {
  const api = useMemo(
    () => createChatApi(config.controllerUrl, config.sectionId),
    [config.controllerUrl, config.sectionId]
  );

  const thread = useAgenticThread(api);
  const messagesHook = useMessages();
  const interrupts = usePendingInterrupts();
  const runStatus = useRunStatus({ caseCompleteMarker: config.caseCompleteMarker });

  const [debugEvents, setDebugEvents] = useState<AgUiEvent[]>([]);
  /**
   * `autoStartFired` is a process-local guard so the kickoff token is sent
   * at most once per page load even when the auto-start effect re-runs.
   * We additionally gate on server-state below so a refresh in the middle
   * of an active conversation never triggers the kickoff.
   */
  const [autoStartFired, setAutoStartFired] = useState(false);

  /* ---------- AG-UI event forwarding ------------------------------------- */

  const onEvent = useCallback((ev: AgUiEvent) => {
    if (config.showDebug) {
      setDebugEvents((prev) => {
        const next = prev.concat(ev);
        if (next.length > MAX_DEBUG_EVENTS) next.splice(0, next.length - MAX_DEBUG_EVENTS);
        return next;
      });
    }

    messagesHook.handleAgUiEvent(ev);
    interrupts.handleAgUiEvent(ev);
    runStatus.handleAgUiEvent(ev);
  }, [config.showDebug, messagesHook, interrupts, runStatus]);

  const stream = useAgUiStream({
    controllerUrl: config.controllerUrl,
    sectionId: config.sectionId,
    onEvent,
    onError: (msg) => runStatus.markError(msg),
    onComplete: () => {
      // After the stream ends, sync from server so message ids match the
      // DB and the persisted pending_interrupts column matches what the
      // RUN_FINISHED event carried. Do it SILENTLY (no full-screen
      // spinner) so the conversation never flashes/jumps between the last
      // streamed token and the reconciled history.
      void thread.refresh({ silent: true });
    },
  });

  /* ---------- Server -> client sync -------------------------------------- */

  // Sync persisted messages into the messages hook when they load.
  const lastSyncedMessagesRef = useRef<string>('');
  useEffect(() => {
    const fingerprint = thread.messages.map((m) => `${m.id}:${m.content.length}`).join('|');
    if (fingerprint !== lastSyncedMessagesRef.current) {
      lastSyncedMessagesRef.current = fingerprint;
      messagesHook.setInitialMessages(thread.messages);
    }
  }, [thread.messages, messagesHook]);

  // Sync persisted pending_interrupts into the interrupts hook so the
  // UI can resume mid-conversation after a page refresh. The PHP
  // controller already returns the normalised `PendingInterrupt` shape,
  // so we just hand the array straight to the hook.
  const lastSyncedInterruptsRef = useRef<string>('');
  useEffect(() => {
    const list: PendingInterrupt[] = thread.thread?.pendingInterrupts ?? [];
    const fingerprint = list.map((i) => i.interruptId).join('|');
    if (fingerprint !== lastSyncedInterruptsRef.current) {
      lastSyncedInterruptsRef.current = fingerprint;
      interrupts.setInitial(list);
    }
  }, [thread.thread, interrupts]);

  // Detect case-complete by inspecting the last assistant message.
  useEffect(() => {
    const last = [...messagesHook.messages].reverse().find((m) => m.role === 'assistant');
    if (last && isCaseCompleteText(last.content, config.caseCompleteMarker)) {
      runStatus.markComplete();
    }
  }, [config.caseCompleteMarker, messagesHook.messages, runStatus]);

  /* ---------- Actions ----------------------------------------------------- */

  const startThread = useCallback(async () => {
    runStatus.beginStarting();
    // Slot map + module content are resolved server-side from the
    // section/admin configuration, so we send no body fields here.
    const startResult = await api.startThread();
    if (!startResult.ok) {
      runStatus.markError(startResult.error);
      return;
    }
    if (config.autoStart) {
      messagesHook.appendUserMessage(config.autoStartToken);
      await stream.start({ message: config.autoStartToken });
    }
  }, [api, config, messagesHook, runStatus, stream]);

  const resetThread = useCallback(async () => {
    stream.abort();
    const result = await api.resetThread();
    if (!result.ok) {
      runStatus.markError(result.error);
      return;
    }
    // Show the fresh thread (the reset response carries it) BEFORE clearing
    // the local state: cleared state next to the old server messages made
    // the sync effect copy the old conversation back, and its
    // "Case complete." locked the new thread.
    thread.setThread(result.data.thread);
    messagesHook.clear();
    interrupts.clear();
    runStatus.reset();
    setAutoStartFired(false);
    lastSyncedMessagesRef.current = '';
    lastSyncedInterruptsRef.current = '';
  }, [api, interrupts, messagesHook, runStatus, stream, thread]);

  /**
   * End chat: after a confirmation the server closes the thread exactly
   * like a backend "Case complete." (read-only, memory rules run), and the
   * chat shows the completion notice.
   */
  const endThread = useCallback(async () => {
    // the dialog renders HTML; the labels are plain text
    const confirmed = await showConfirm({
      title: escapeHtml(config.labels.endChatLabel),
      message: escapeHtml(config.labels.endChatConfirm),
      confirmLabel: escapeHtml(config.labels.endChatLabel),
    });
    if (!confirmed) return;
    const result = await api.endThread();
    if (!result.ok) {
      runStatus.markError(result.error);
      return;
    }
    thread.setThread(result.data.thread);
    runStatus.markComplete();
  }, [api, config.labels, runStatus, thread]);

  /**
   * Send a user message.
   *
   * When one or more HITL interrupts are pending, the user reply is
   * routed back as a strict-AG-UI resume payload that covers EVERY
   * open interrupt (the PHP bridge then translates the array back into
   * the legacy `{ interrupts: [{ id, value }] }` shape). When no
   * interrupts are pending the message starts a fresh run.
   *
   * Optimistically clearing the local pending list mirrors the
   * upstream behaviour: the next RUN_FINISHED will either re-add the
   * interrupts (multi-turn HITL) or end the run cleanly.
   */
  const sendMessage = useCallback(async (text: string) => {
    if (runStatus.caseClosed) return;
    messagesHook.appendUserMessage(text);

    const open = interrupts.interrupts;
    if (open.length > 0) {
      const resume: ResumeEntry[] = open.map((interrupt) => ({
        interruptId: interrupt.interruptId,
        status: 'resolved',
        payload: { text },
      }));
      // Clear locally so the UI flips out of "awaiting_input"
      // immediately for every open interrupt. The next RUN_FINISHED
      // will either re-add some of them or finish the run.
      for (const interrupt of open) {
        interrupts.resolve(interrupt.interruptId);
      }
      await stream.start({ message: text, resume });
      return;
    }

    await stream.start({ message: text });
  }, [interrupts, messagesHook, runStatus.caseClosed, stream]);

  /**
   * Auto-start gating.
   *
   * Fires ONCE per page load when:
   *   - the section is configured with auto-start AND
   *   - we have synced server state at least once (`thread.loading` is false) AND
   *   - the persisted thread has no visible messages AND
   *   - the persisted thread is not already complete AND
   *   - the persisted thread has no HITL interrupts waiting on a reply
   *
   * Using `thread.messages.length` (server-side count) rather than
   * `messagesHook.messages.length` (client-side, populated asynchronously
   * by the sync effect above) avoids a race where the auto-start effect
   * runs before the sync effect copies the server messages over, which
   * caused the kickoff to fire on every refresh.
   */
  useEffect(() => {
    if (autoStartFired) return;
    if (thread.loading) return;
    if (!config.autoStart) return;
    if (thread.thread?.isCompleted) return;
    if (thread.thread?.status === 'completed') return;
    if ((thread.thread?.pendingInterrupts ?? []).length > 0) return;
    if (thread.messages.length > 0) return;

    setAutoStartFired(true);
    void startThread();
  }, [
    autoStartFired,
    config.autoStart,
    startThread,
    thread.loading,
    thread.messages.length,
    thread.thread,
  ]);

  /* ---------- Render ------------------------------------------------------ */

  if (thread.loading) {
    return (
      <section className="agentic-chat agentic-chat--loading">
        <div className="agentic-chat__loading">
          <i className="fa fa-spinner fa-spin mr-2" /> {config.labels.loadingText}
        </div>
      </section>
    );
  }

  const caseClosed = runStatus.caseClosed || (thread.thread?.isCompleted ?? false);
  const showStart =
    !config.autoStart && messagesHook.messages.length === 0 && !caseClosed;
  // The "start a new thread" button is gated by the section flag so a
  // finished conversation can be locked read-only when desired.
  const showReset =
    config.showNewThreadButton && (messagesHook.messages.length > 0 || caseClosed);
  // End chat only once the participant has replied: before that there is
  // no conversation to remember.
  const hasUserReply = messagesHook.messages.some(
    (m) => m.role === 'user' && m.content.trim() !== '' && m.content.trim() !== config.autoStartToken
  );
  const showEnd = config.showEndChatButton && !caseClosed && hasUserReply;

  return (
    <ChatShell
      labels={config.labels}
      locale={config.locale}
      personas={config.personas}
      slotMap={config.personaSlotMap}
      messages={messagesHook.messages}
      inFlight={messagesHook.inFlight}
      activePersonaKey={messagesHook.currentPersonaKey}
      handoffTarget={messagesHook.handoffTarget}
      caseCompleteMarker={config.caseCompleteMarker}
      status={runStatus.status}
      isStreaming={stream.isStreaming}
      caseClosed={caseClosed}
      errorMessage={runStatus.error || thread.error}
      showStart={showStart}
      showReset={showReset}
      showEnd={showEnd}
      showPersonaStrip={config.showPersonaStrip}
      showRunStatus={config.showRunStatus}
      showDebug={config.showDebug}
      events={debugEvents}
      autoStartToken={config.autoStartToken}
      enableSpeechToText={config.enableSpeechToText}
      speechToTextModel={config.speechToTextModel}
      sectionId={config.sectionId}
      controllerUrl={config.controllerUrl}
      pendingInterrupts={interrupts.interrupts}
      onSend={(text) => void sendMessage(text)}
      onStart={() => void startThread()}
      onReset={() => void resetThread()}
      onEnd={() => void endThread()}
    />
  );
};
