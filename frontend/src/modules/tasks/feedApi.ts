import { call } from '../../app/api'
import { tasksApi, type Attachment, type Message, type PollResult, type ReadMark } from './api'
import { TASK_SAVED } from './shell/nav'
import type { RealtimeEvent } from '../../plan/realtime'

/**
 * Стрічка, яку малює TaskChat: задача або заявка (SupplyFeed на бекенді віддає
 * заявку в тому самому форматі повідомлень). Від суб'єкта чату потрібні лише ці поля.
 */
export interface FeedSubject {
    id: number
    status: string
    messages: Message[]
    files: Attachment[]
    reads: ReadMark[]
    readUpTo: number | null
    /** Задачу відкрито без людини біля екрана: до цього id показане, але ще не прочитане. */
    unconfirmedUpTo?: number
    now?: string
    /** attach: false — коментувати можна, а файли ні (директор у заявці). */
    can: { comment: boolean; attach?: boolean }
}

export interface FeedPoll extends PollResult {
    /** true — у відповіді вся стрічка (заявки): що зникло на сервері, зникає й тут. */
    full?: boolean
    files?: Attachment[]
}

/** Як читати й писати стрічку. Методу немає — немає й кнопки. */
export interface FeedApi {
    /** seen=false — людини біля екрана немає (app/attention.ts): стрічка не позначає прочитаним. */
    poll(after: number, pending: number[], changedSince: string | null, seen?: boolean): Promise<FeedPoll>
    /** Людина повернулась до екрана — позначити прочитаним до upTo (лише задачі). */
    confirmRead?(upTo: number): Promise<unknown>
    /** Нове повідомлення (й файли). Повертає те, що з'явилось у стрічці. */
    post(text: string, files: File[], mentions: number[], replyTo?: number | null): Promise<Message[]>
    edit?(messageId: number, text: string): Promise<Message>
    /** Правка разом із файлами: прибрати (id) і додати нові. Немає — у правці лише текст. */
    editFiles?(messageId: number, text: string, remove: number[], files: File[]): Promise<Message>
    pin?(messageId: number, on: boolean): Promise<Message>
    star?(messageId: number, on: boolean): Promise<Message>
    /** Видалити. null — повідомлення зникає зі стрічки зовсім (документ заявки). */
    remove?(m: Message): Promise<Message | null>
    features: { reply: boolean; pin: boolean; star: boolean; mentions: boolean }
    /** Що сказати в тості «… · Скасувати». */
    removedText?: string
    placeholder?: string
    /** Як часто опитувати (мс) без живого каналу. Задача — 4 с; заявка віддає всю стрічку, тож рідше. */
    intervalMs?: number
    /** Чиї живі події оновлюють стрічку (з Mercure опитування — лише запасне, раз на хвилину). */
    live?: (event: RealtimeEvent) => boolean
    /** post повертає всю стрічку в порядку сервера (заявка), а не лише нові повідомлення. */
    fullFeed?: boolean
    /** Після власного повідомлення: задача — перечитати дошку. */
    onSaved?(): void
}

export function taskFeed(id: number): FeedApi {
    return {
        poll: (after, pending, changedSince, seen) => tasksApi.poll(id, after, pending, changedSince, seen),
        confirmRead: (upTo) => tasksApi.markRead(id, upTo),
        post: async (text, files, mentions, replyTo) => [await tasksApi.post(id, text, files, mentions, replyTo)],
        edit: (messageId, text) => tasksApi.editMessage(id, messageId, text),
        editFiles: (messageId, text, remove, files) => tasksApi.editMessageFiles(id, messageId, text, remove, files),
        pin: (messageId, on) => tasksApi.pinMessage(id, messageId, on),
        star: (messageId, on) => tasksApi.starMessage(id, messageId, on),
        // keepalive: запит доживе, навіть якщо людина закриває вкладку під час «Скасувати».
        remove: (m) => call<Message>(`/api/tasks/${id}/messages/${m.id}`, { method: 'DELETE', keepalive: true }),
        features: { reply: true, pin: true, star: true, mentions: true },
        removedText: 'Повідомлення видалено',
        live: (e) => e.subject.type === 'task' && e.subject.id === id,
        onSaved: () => window.dispatchEvent(new Event(TASK_SAVED)),
    }
}
