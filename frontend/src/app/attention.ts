/**
 * Чи людина справді біля екрана (рішення Івана 26.11): «прочитано» ставимо лише тоді, коли
 * вкладку видно І за останні 2 хв була дія людини (миша, клавіатура, дотик, колесо чи прокрутка ними).
 * Автооновлення сторінки після простою, фонове опитування й живі події нічого не прочитують:
 * згадка на відкритій задачі на порожньому моніторі лишається в «Чекають моєї відповіді»,
 * поки людина не повернеться й не поворушить мишею — тоді прочитане й позначається (onUserBack).
 *
 * Сторінку щойно відкрили (клік, посилання з Telegram) — людина тут. Сторінку перезавантажив
 * idleReload — ні (позначка в sessionStorage, див. markIdleReload).
 */
export const PRESENT_MS = 2 * 60_000
const IDLE_RELOAD_KEY = 'plan:idle-reload'
// Без scroll: подію прокрутки браузер шле як «справжню» і тоді, коли прокручує код; людину видно з колеса/дотику/клавіш.
const ACTIVITY = ['pointerdown', 'pointermove', 'keydown', 'wheel', 'touchstart', 'input'] as const
const BACK_THROTTLE_MS = 2000

let lastSeen = 0
let lastBack = 0
const listeners = new Set<() => void>()

const visible = (): boolean => typeof document === 'undefined' || document.visibilityState === 'visible'

function cameByIdleReload(): boolean {
    try {
        const flag = sessionStorage.getItem(IDLE_RELOAD_KEY) !== null
        sessionStorage.removeItem(IDLE_RELOAD_KEY)
        return flag
    } catch {
        return false
    }
}

/** Викликає idleReload перед перезавантаженням: нова сторінка не вважатиме людину присутньою. */
export function markIdleReload(): void {
    try {
        sessionStorage.setItem(IDLE_RELOAD_KEY, '1')
    } catch {
        // Без sessionStorage нова сторінка вважатиме, що людина тут, — як до цієї зміни.
    }
}

export function userPresent(): boolean {
    return visible() && Date.now() - lastSeen < PRESENT_MS
}

/** Людина діє на видимій вкладці (не частіше ніж раз на 2 с). Повертає функцію відписки. */
export function onUserBack(cb: () => void): () => void {
    listeners.add(cb)
    return () => listeners.delete(cb)
}

let installed = false

export function installAttention(): void {
    if (installed || typeof window === 'undefined') return
    installed = true
    // Позначку знімаємо завжди (і на прихованій вкладці), інакше її «зʼїсть» наступне ручне F5.
    const byIdleReload = cameByIdleReload()
    if (visible() && !byIdleReload) lastSeen = Date.now()
    let lastX = NaN
    let lastY = NaN
    const onActivity = (event: Event) => {
        if (!event.isTrusted || !visible()) return
        // Браузер шле pointermove і під нерухомим курсором, коли під ним змінюється сторінка — це не людина.
        if (event.type === 'pointermove' && event instanceof PointerEvent) {
            if (event.screenX === lastX && event.screenY === lastY) return
            lastX = event.screenX
            lastY = event.screenY
        }
        lastSeen = Date.now()
        if (lastSeen - lastBack < BACK_THROTTLE_MS) return
        lastBack = lastSeen
        for (const cb of listeners) cb()
    }
    for (const type of ACTIVITY) window.addEventListener(type, onActivity, { capture: true, passive: true })
}
