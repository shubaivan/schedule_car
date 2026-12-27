import { onBeforeUnmount } from 'vue'
import { markIdleReload } from './attention'

/**
 * Автооновлення сторінки, коли нею не користуються (прохання Олександра 25.11): «План» у
 * більшості людей відкритий цілий день, і без перезавантаження екран застаріває. Через 10 хв
 * без жодної дії людини (миша, клавіатура, дотик, колесо) сторінка перезавантажується на тій самій
 * адресі — підтягуються свіжі дані й нова збірка після деплою.
 *
 * Не перезавантажуємо, якщо щось можна втратити:
 *  - курсор у полі вводу або людина щось набрала й не відправила (чернетка, форма);
 *  - прикріплено файли, але ще не відправлено (useIdleReloadHold у полях повідомлень і формах),
 *    або ще летить запит на збереження/завантаження;
 *  - відкрито перегляд файлу.
 * Що вже лежить в адресі (фільтри Пошуку, дати) або збережено окремо (чернетки «Звʼязку»,
 * data-idle-safe) — не заважає: після перезавантаження воно повернеться. Пошукові поля-фільтри
 * (type="search") теж не заважають: їх легко набрати знову, а екран має оновлюватись.
 *  - немає мережі або сервер зараз не віддає сторінку (деплой) — інакше замість «Плану»
 *    лишилась би сторінка помилки, яка вже сама не оновиться.
 * Тоді чекаємо далі й пробуємо знову. Прихована вкладка не перезавантажується, а коли людина
 * на неї повертається після 10+ хв — перезавантажується одразу, ще до першого кліку.
 */
export const IDLE_RELOAD_MS = 10 * 60_000
const CHECK_MS = 30_000

/** Лише дії людини (isTrusted): прокрутку й фокус, які робить сам код (новий лист у чаті), не рахуємо. */
const ACTIVITY = ['pointerdown', 'pointermove', 'keydown', 'wheel', 'touchstart', 'input'] as const
/** Запит, що висить довше 30 хв (більше за 10 хв простою плюс повільне завантаження), вважаємо мертвим — щоб один завислий POST не вимкнув оновлення на весь день. */
const WRITE_STALE_MS = 30 * 60_000

/** Поля, у яких людина щось набирала (подія input), — лише вони можуть бути незбереженими. */
const touched = new Set<HTMLElement>()
let lastActivity = Date.now()
const writes = new Map<number, number>()
let writeSeq = 0
let checking = false
const holds = new Set<() => boolean>()

/**
 * Компонент тримає незбережене, якого не видно в полях (прикріплені, але не відправлені файли):
 * поки getter повертає true — не перезавантажуємо. Знімається сам при виході з компонента.
 */
export function useIdleReloadHold(active: () => boolean): void {
    holds.add(active)
    onBeforeUnmount(() => holds.delete(active))
}

/** У «Плані» вікон поверх сторінки немає (правило 14.11) — лише перегляд файлу. */
const OVERLAYS = '.t-viewer, dialog[open]'
const UNCHECKED_TYPES = new Set(['button', 'submit', 'reset', 'image', 'hidden', 'range', 'color'])

const hidden = (): boolean => document.visibilityState === 'hidden'

function visible(el: Element): boolean {
    return el.getClientRects().length > 0
}

function isEditable(el: Element | null): boolean {
    if (!el) return false
    if (el instanceof HTMLTextAreaElement || el instanceof HTMLSelectElement) return !el.disabled
    if (el instanceof HTMLInputElement) return !el.disabled && !el.readOnly && !UNCHECKED_TYPES.has(el.type)
    return el instanceof HTMLElement && el.isContentEditable
}

const TEXT_TYPES = new Set(['text', 'search', 'email', 'tel', 'url', 'number', 'password', 'date', 'datetime-local', 'time', 'month', 'week'])

function isTextEntry(el: HTMLElement): boolean {
    if (el instanceof HTMLTextAreaElement) return !el.disabled && !el.readOnly
    if (el instanceof HTMLInputElement) return !el.disabled && !el.readOnly && TEXT_TYPES.has(el.type)
    return el.isContentEditable
}

/** Значення є серед параметрів адреси — отже, після перезавантаження воно повернеться. */
function inUrl(value: string): boolean {
    const params = new URLSearchParams(window.location.search)
    for (const v of params.values()) if (v.trim() === value) return true
    return false
}

function unsaved(el: HTMLElement): boolean {
    if (el.closest('[data-idle-safe]')) return false
    if (el instanceof HTMLInputElement) {
        if (el.type === 'file') return (el.files?.length ?? 0) > 0
        if (el.type === 'search') return false
        const inForm = el.closest('form:not([role="search"])') !== null
        if (el.type === 'checkbox' || el.type === 'radio') return inForm
        const value = el.value.trim()
        // Справжня форма — будь-що набране незбережене; фільтр поза формою — лише якщо його немає в адресі.
        return value !== '' && (inForm || !inUrl(value))
    }
    if (el instanceof HTMLSelectElement) return el.closest('form:not([role="search"])') !== null
    if (el instanceof HTMLTextAreaElement) return el.value.trim() !== ''
    return el.isContentEditable && (el.textContent ?? '').trim() !== ''
}

/** Причина не перезавантажувати зараз або null — можна. */
export function idleReloadBlocker(): string | null {
    const now = Date.now()
    for (const started of writes.values()) if (now - started < WRITE_STALE_MS) return 'saving'
    for (const active of holds) if (active()) return 'hold'
    // Курсор у полі з текстом (навіть якщо ще нічого не змінено) — людина, мабуть, редагує.
    const active = document.activeElement
    if (active instanceof HTMLElement && isTextEntry(active) && unsaved(active)) return 'focus'
    for (const el of touched) {
        if (!el.isConnected) {
            touched.delete(el)
            continue
        }
        if (unsaved(el)) return 'unsaved'
    }
    for (const input of document.querySelectorAll<HTMLInputElement>('input[type="file"]')) {
        if ((input.files?.length ?? 0) > 0) return 'file'
    }
    for (const el of document.querySelectorAll(OVERLAYS)) if (visible(el)) return 'overlay'
    if (typeof navigator !== 'undefined' && navigator.onLine === false) return 'offline'
    return null
}

/** Сервер віддає цю сторінку (а не 502 під час деплою чи редирект на вхід через збій). */
async function serverReady(): Promise<boolean> {
    try {
        const response = await fetch(window.location.href, { method: 'GET', cache: 'no-store', credentials: 'same-origin', headers: { Accept: 'text/html' } })
        return response.ok
    } catch {
        return false
    }
}

async function check(): Promise<void> {
    if (checking || hidden()) return
    if (Date.now() - lastActivity < IDLE_RELOAD_MS) return
    if (idleReloadBlocker() !== null) return
    checking = true
    try {
        if (!(await serverReady())) return
        // Поки чекали відповідь, людина повернулась або почала щось робити — не чіпаємо.
        if (Date.now() - lastActivity < IDLE_RELOAD_MS || idleReloadBlocker() !== null || hidden()) return
        // Нова сторінка не вважатиме людину присутньою — нічого не прочитає, поки та не повернеться.
        markIdleReload()
        window.location.reload()
    } finally {
        checking = false
    }
}

/** Рахуємо запити, що змінюють дані (збереження, завантаження файлів), — поки летять, не перезавантажуємо. */
function trackWrites(): void {
    const original = window.fetch.bind(window)
    window.fetch = (input: RequestInfo | URL, init?: RequestInit) => {
        const method = (init?.method ?? (input instanceof Request ? input.method : 'GET')).toUpperCase()
        if (method === 'GET' || method === 'HEAD') return original(input, init)
        const id = ++writeSeq
        writes.set(id, Date.now())
        return original(input, init).finally(() => writes.delete(id))
    }
}

let installed = false

export function installIdleReload(): void {
    if (installed || typeof window === 'undefined') return
    installed = true
    trackWrites()

    const onActivity = (event: Event) => {
        if (event.isTrusted) lastActivity = Date.now()
    }
    for (const type of ACTIVITY) window.addEventListener(type, onActivity, { capture: true, passive: true })
    window.addEventListener(
        'input',
        (event) => {
            const target = event.target
            if (event.isTrusted && target instanceof HTMLElement && isEditable(target)) touched.add(target)
        },
        { capture: true, passive: true },
    )
    // «Назад» у «План» з іншої сторінки (сторінка з bfcache) — людина щойно діяла, не перезавантажуємо одразу.
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) lastActivity = Date.now()
    })
    // Повернулись на вкладку після довгої відсутності — оновлюємо одразу (сама поява вкладки — не дія).
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') void check()
    })
    window.setInterval(() => void check(), CHECK_MS)
}
