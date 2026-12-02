/**
 * useMessages - keeps the visible message list in sync with the AG-UI
 * stream.
 *
 * Persisted messages (loaded from `get_thread`) are stored in state.
 * In-flight assistant text is buffered in a ref keyed by AG-UI
 * `messageId`, and committed to `messages` when `TEXT_MESSAGE_END`
 * fires. Each finalised assistant message inherits the speaker
 * metadata streamed alongside its TEXT_MESSAGE_* lifecycle
 * (`authorName`, `sourceExecutorId`, `authorPersonaKey`, …) so the
 * renderer can resolve avatars/names from the message itself rather
 * than from transient global handoff state.
 *
 * Streamed deltas are rendered at most once per animation frame: a reply
 * arrives token by token, and re-rendering (and re-parsing the markdown)
 * for every token made long replies stutter. START / END render at once.
 */
import { useCallback, useEffect, useRef, useState } from 'react';
import type {
  AgUiEvent,
  AssistantSpeakerMetadata,
  ChatMessage,
  InFlightMessage,
} from '../types';
import {
  extractHandoffTarget,
  getMessageId,
} from '../utils/ag-ui-events';

export interface UseMessagesResult {
  messages: ChatMessage[];
  inFlight: InFlightMessage[];
  setInitialMessages: (messages: ChatMessage[]) => void;
  appendUserMessage: (text: string) => void;
  handleAgUiEvent: (event: AgUiEvent) => void;
  clear: () => void;
  /**
   * Persona key of the CURRENT speaker, derived from speaker metadata on
   * STEP_STARTED / TEXT_MESSAGE_* / ACTIVITY_SNAPSHOT events. A handoff
   * tool call does NOT change this — see `handoffTarget`.
   */
  currentPersonaKey: string | null;
  /**
   * Raw target of an in-flight `handoff_to_<x>` tool call (persona key,
   * name or executor id). Set when the mediator hands off and cleared as
   * soon as the next speaker actually starts. Lets the UI show
   * "Handing off to X" without prematurely switching the active speaker.
   */
  handoffTarget: string | null;
}

/** Events whose author is the agent that is writing now (see handleAgUiEvent). */
const SPEAKER_CHANGING_EVENTS = new Set<string>([
  'TEXT_MESSAGE_START',
  'TEXT_MESSAGE_CONTENT',
  'TEXT_MESSAGE_CHUNK',
]);

let optimisticIdCounter = 0;
function nextOptimisticId(): number {
  // Negative ids so they don't collide with real DB rows.
  optimisticIdCounter += 1;
  return -1000 - optimisticIdCounter;
}

/**
 * Extract any speaker metadata fields the event carries (camelCase
 * only; the bridge has already normalised the snake_case originals).
 */
function speakerFromEvent(ev: AgUiEvent): AssistantSpeakerMetadata {
  const out: AssistantSpeakerMetadata = {};
  if (typeof ev.authorName === 'string') out.authorName = ev.authorName;
  if (typeof ev.sourceExecutorId === 'string') out.sourceExecutorId = ev.sourceExecutorId;
  if (typeof ev.authorSlot === 'string') out.authorSlot = ev.authorSlot;
  if (typeof ev.authorPersonaKey === 'string') out.authorPersonaKey = ev.authorPersonaKey;
  if (typeof ev.runId === 'string') out.runId = ev.runId;
  return out;
}

function mergeSpeaker(
  base: AssistantSpeakerMetadata,
  next: AssistantSpeakerMetadata
): AssistantSpeakerMetadata {
  return {
    ...base,
    ...Object.fromEntries(
      Object.entries(next).filter(([, v]) => v !== undefined && v !== '')
    ),
  };
}

export function useMessages(): UseMessagesResult {
  const [messages, setMessages] = useState<ChatMessage[]>([]);
  const [inFlight, setInFlight] = useState<InFlightMessage[]>([]);
  const [currentPersonaKey, setCurrentPersonaKeyState] = useState<string | null>(null);
  const [handoffTarget, setHandoffTargetState] = useState<string | null>(null);
  // Latest values for new bubbles, independent of when the stream callback
  // captured handleAgUiEvent.
  const currentPersonaKeyRef = useRef<string | null>(null);
  const handoffTargetRef = useRef<string | null>(null);
  const setCurrentPersonaKey = useCallback((key: string | null) => {
    currentPersonaKeyRef.current = key;
    setCurrentPersonaKeyState(key);
  }, []);
  const setHandoffTarget = useCallback((target: string | null) => {
    handoffTargetRef.current = target;
    setHandoffTargetState(target);
  }, []);

  /**
   * Speaker of a bubble whose events do not name an author yet (v1.2.0):
   * the pending handoff target (the persona about to speak), else the last
   * speaker. Before, the last speaker always won, so after a handoff the
   * new persona's bubble and "X is typing…" named the previous speaker
   * until the message ended.
   */
  const fallbackSpeaker = useCallback((speaker: AssistantSpeakerMetadata): Partial<InFlightMessage> => {
    if (speaker.authorPersonaKey || speaker.authorName || speaker.sourceExecutorId) return {};
    if (handoffTargetRef.current) return { authorName: handoffTargetRef.current, speakerGuessed: true };
    return currentPersonaKeyRef.current
      ? { authorPersonaKey: currentPersonaKeyRef.current, speakerGuessed: true }
      : {};
  }, []);

  /** Speaker metadata arriving later: it replaces a guessed speaker, else it is merged. */
  const withLateSpeaker = useCallback((buf: InFlightMessage, speaker: AssistantSpeakerMetadata): InFlightMessage => {
    const named = speaker.authorPersonaKey || speaker.authorName || speaker.sourceExecutorId;
    if (buf.speakerGuessed && named) {
      return {
        ...buf,
        authorPersonaKey: undefined,
        authorName: undefined,
        sourceExecutorId: undefined,
        authorSlot: undefined,
        ...mergeSpeaker({}, speaker),
        speakerGuessed: false,
      };
    }
    return { ...buf, ...mergeSpeaker(buf, speaker) };
  }, []);

  const buffersRef = useRef<Record<string, InFlightMessage>>({});
  const frameRef = useRef<number | null>(null);

  const commitInFlight = useCallback(() => {
    if (frameRef.current !== null) {
      cancelAnimationFrame(frameRef.current);
      frameRef.current = null;
    }
    setInFlight(Object.values(buffersRef.current));
  }, []);

  /** Render the buffered deltas with the next animation frame. */
  const scheduleCommit = useCallback(() => {
    if (frameRef.current !== null) return;
    frameRef.current = requestAnimationFrame(() => {
      frameRef.current = null;
      setInFlight(Object.values(buffersRef.current));
    });
  }, []);

  useEffect(() => () => {
    if (frameRef.current !== null) cancelAnimationFrame(frameRef.current);
  }, []);

  const setInitialMessages = useCallback((next: ChatMessage[]) => {
    setMessages(next);
    buffersRef.current = {};
    commitInFlight();
  }, [commitInFlight]);

  const appendUserMessage = useCallback((text: string) => {
    setMessages((prev) => [
      ...prev,
      {
        id: nextOptimisticId(),
        role: 'user',
        content: text,
        context: null,
        created_at: new Date().toISOString(),
      },
    ]);
    // A user message starts a new run: who answers is only known once its
    // first turn starts (STEP_STARTED). Until then show no name rather than
    // the last speaker of the previous run.
    setCurrentPersonaKey(null);
    setHandoffTarget(null);
  }, [setCurrentPersonaKey, setHandoffTarget]);

  const clear = useCallback(() => {
    setMessages([]);
    buffersRef.current = {};
    commitInFlight();
    setCurrentPersonaKey(null);
    setHandoffTarget(null);
  }, [commitInFlight, setCurrentPersonaKey, setHandoffTarget]);

  const handleAgUiEvent = useCallback((event: AgUiEvent) => {
    const messageId = getMessageId(event);
    const speaker = speakerFromEvent(event);

    // Who is writing changes only on an agent's own text, or on a completed
    // handoff (the bridge sets `nextSpeakerPersonaKey` on the handoff tool
    // result and on `handoff_sent`). The persona strip and typing indicator
    // follow, and any pending handoff is resolved.
    //
    // STEP_STARTED / ACTIVITY_SNAPSHOT are not speaker changes: the backend
    // relays every message to all agents, so agents that do not write get
    // steps too. TOOL_CALL_* and TEXT_MESSAGE_END are not either: they
    // belong to the speaker that is finishing (the mediator's handoff call
    // comes after it announced the NEXT speaker).
    if (typeof event.nextSpeakerPersonaKey === 'string' && event.nextSpeakerPersonaKey !== '') {
      setCurrentPersonaKey(event.nextSpeakerPersonaKey);
      setHandoffTarget(null);
    } else if (speaker.authorPersonaKey && SPEAKER_CHANGING_EVENTS.has(event.type)) {
      setCurrentPersonaKey(speaker.authorPersonaKey);
      setHandoffTarget(null);
    }

    switch (event.type) {
      case 'TEXT_MESSAGE_START': {
        if (!messageId) return;
        buffersRef.current[messageId] = {
          id: messageId,
          role: (event.role as InFlightMessage['role']) || 'assistant',
          text: '',
          isComplete: false,
          startedAt: Date.now(),
          messageId,
          ...speaker,
          ...fallbackSpeaker(speaker),
        };
        // A bubble is starting to stream → any pending handoff is resolved
        // (after the fallback above has used it).
        setHandoffTarget(null);
        commitInFlight();
        return;
      }

      case 'TEXT_MESSAGE_CONTENT': {
        if (!messageId) return;
        const buf = buffersRef.current[messageId] ?? {
          id: messageId,
          role: 'assistant' as InFlightMessage['role'],
          text: '',
          isComplete: false,
          startedAt: Date.now(),
          messageId,
          ...speaker,
          ...fallbackSpeaker(speaker),
        };
        const delta = typeof event.delta === 'string' ? event.delta : '';
        // Late-arriving speaker metadata: some backend variants only
        // name the executor on the first CONTENT event.
        const next: InFlightMessage = { ...withLateSpeaker(buf, speaker), text: buf.text + delta };
        buffersRef.current[messageId] = next;
        scheduleCommit();
        return;
      }

      case 'TEXT_MESSAGE_END': {
        if (!messageId) return;
        const buf = buffersRef.current[messageId];
        if (!buf) return;

        if (buf.text.trim().length > 0 && buf.role !== 'user') {
          const persistedContext: ChatMessage['context'] = {
            messageId: buf.messageId ?? messageId,
            authorPersonaKey: buf.authorPersonaKey,
            authorName: buf.authorName,
            sourceExecutorId: buf.sourceExecutorId,
            authorSlot: buf.authorSlot,
            runId: buf.runId,
          };
          setMessages((prev) => [
            ...prev,
            {
              id: nextOptimisticId(),
              role: 'assistant',
              content: buf.text,
              context: persistedContext,
              created_at: new Date().toISOString(),
            },
          ]);
        }

        delete buffersRef.current[messageId];
        commitInFlight();
        return;
      }

      case 'TEXT_MESSAGE_CHUNK': {
        if (!messageId) return;
        const buf = buffersRef.current[messageId] ?? {
          id: messageId,
          role: (event.role as InFlightMessage['role']) || 'assistant',
          text: '',
          isComplete: false,
          startedAt: Date.now(),
          messageId,
          ...speaker,
          ...fallbackSpeaker(speaker),
        };
        const delta = typeof event.delta === 'string' ? event.delta : '';
        buffersRef.current[messageId] = {
          ...withLateSpeaker(buf, speaker),
          text: buf.text + delta,
        };
        scheduleCommit();
        return;
      }

      case 'TOOL_CALL_START': {
        const handoffKey = extractHandoffTarget(event);
        if (handoffKey) {
          // Record the handoff target only; the active speaker stays put
          // until the target actually starts streaming. The UI shows a
          // "Handing off to X" hint in the meantime.
          setHandoffTarget(handoffKey);
        }
        return;
      }

      case 'MESSAGES_SNAPSHOT': {
        if (!Array.isArray(event.messages)) return;
        const snap = event.messages
          .filter((m): m is { id?: string; role?: string; content?: string } => !!m && typeof m === 'object')
          .filter((m) => typeof m.content === 'string' && (m.role === 'user' || m.role === 'assistant' || m.role === 'system'))
          .map((m) => ({
            id: nextOptimisticId(),
            role: m.role as ChatMessage['role'],
            content: String(m.content),
            context: { messageId: m.id ?? undefined, source: 'snapshot' },
            created_at: new Date().toISOString(),
          }));
        setMessages(snap);
        return;
      }

      default:
        return;
    }
  }, [commitInFlight, scheduleCommit, fallbackSpeaker, withLateSpeaker, setCurrentPersonaKey, setHandoffTarget]);

  return {
    messages,
    inFlight,
    setInitialMessages,
    appendUserMessage,
    handleAgUiEvent,
    clear,
    currentPersonaKey,
    handoffTarget,
  };
}
