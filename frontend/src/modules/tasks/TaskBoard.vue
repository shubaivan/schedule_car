<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useLiveRefresh } from '../../plan/live'
import { useRoute, useRouter } from 'vue-router'
import TaskCard from './TaskCard.vue'
import TaskView from './TaskView.vue'
import Icon from './shell/Icon.vue'
import { TASK_SAVED, useMobile } from './shell/nav'
import { tasksApi, type Board, type TaskItem } from './api'
import { useTasks } from './store'
import { useSession } from '../../app/store'

/**
 * Дошка — колонки за відповіддю клієнта 13.11.2026:
 * Хроніка (усі задачі, де я присутній) · Мої повідомлення (я створив, я писав або до мене звернулись)
 * · Нова заявка · В роботі · Виконана.
 *
 * Розділений екран, як у ПланФіксі: клік по картці відкриває задачу праворуч
 * (адреса /tasks/board/:id), дошка лишається на місці — з фільтрами й прокруткою,
 * зліва лишається одна активна колонка. ↑/↓ (або J/K) — сусідня задача, Esc — закрити.
 * На телефоні — вкладки замість колонок, задача відкривається на весь екран.
 *
 * Колонка догортається до кінця (Олександр 23.11, «як у Планфіксі»): мітка внизу
 * колонки потрапила в поле зору — підвантажуємо ще 50 (IntersectionObserver), до стелі 500;
 * автооновлення просить стільки, скільки вже догорнуто, тож список не стрибає назад до 30.
 */
type Column = keyof Board

const session = useSession()
const store = useTasks()
const route = useRoute()
const router = useRouter()
const mobile = useMobile()

const board = ref<Board | null>(null)
/** Скільки задач у колонці всього (не лише завантажених). */
const totals = ref<Record<Column, number> | null>(null)
/** Стеля однієї колонки на сервері (TaskApiController::BOARD_MAX). */
const MAX = 500
const q = ref(typeof route.query.q === 'string' ? route.query.q : '')
const label = ref<number | null>(null)
const error = ref('')
const filter = ref<HTMLInputElement | null>(null)

const COLUMNS: { key: Column; title: string; color: string; empty: string; status?: boolean }[] = [
    { key: 'chronicle', title: 'Хроніка', color: '#64748b', empty: 'Тут зʼявляться задачі, де ви автор чи учасник.', status: true },
    { key: 'messages', title: 'Мої повідомлення', color: '#db2777', empty: 'Тут задачі, які ви створили, де ви писали або до вас звернулись.', status: true },
    { key: 'new', title: 'Нова заявка', color: '#2563eb', empty: 'Нових заявок немає.' },
    { key: 'work', title: 'В роботі', color: '#7c3aed', empty: 'Нічого в роботі.', status: true },
    { key: 'done', title: 'Виконана', color: '#16a34a', empty: 'Ще нічого не закрито.', status: true },
]
const isColumn = (v: unknown): v is Column => typeof v === 'string' && COLUMNS.some((c) => c.key === v)

const openId = computed(() => (route.params.id ? Number(route.params.id) : null))
/** ?view=chronicle — так на дошку веде «Хроніка», поки немає окремого екрана стрічки. */
const fromQuery = (): Column | null => (isColumn(route.query.col) ? route.query.col : route.query.view === 'chronicle' ? 'chronicle' : null)
const active = ref<Column>(fromQuery() ?? 'new')
// Вкладку обрала людина (або посилання) — розумний вибір за замовчуванням уже не потрібен.
let picked = fromQuery() !== null

const unreadIn = (key: Column) => (board.value ? board.value[key].reduce((s, t) => s + t.unread, 0) : 0)
const activeList = computed(() => (board.value ? board.value[active.value] : []))

/** Перша робоча колонка з непрочитаним («Мої повідомлення» першою), інакше перша непорожня. */
function smartColumn(b: Board): Column {
    const order: Column[] = ['messages', 'new', 'work', 'chronicle']
    return order.find((k) => b[k].some((t) => t.unread > 0)) ?? [...order, 'done' as Column].find((k) => b[k].length) ?? 'new'
}

let debounce: number | undefined
// Кожне завантаження має номер: застосовуємо лише найсвіжішу відповідь, жодне не губимо.
let request = 0
/** Фільтр, під яким завантажено дошку: новий фільтр — колонки знову з першої сторінки. */
let boardKey = ''
const filterKey = () => q.value.trim() + '|' + (label.value ?? '')
async function load() {
    const seq = ++request
    const key = filterKey()
    const current = board.value
    const same = key === boardKey && current !== null
    const loaded: Partial<Record<Column, number>> = {}
    if (same) for (const c of COLUMNS) loaded[c.key] = current[c.key].length
    try {
        await store.load()
        const fresh = await tasksApi.board(q.value.trim(), label.value, loaded)
        if (seq !== request) return
        const { totals: t, ...cols } = fresh
        // Поки йшла відповідь, колонку могли догорнути — хвіст не губимо (без дублів).
        if (same && boardKey === key && board.value) {
            for (const c of COLUMNS) cols[c.key] = mergeTail(cols[c.key], board.value[c.key])
        }
        board.value = cols
        totals.value = t
        exhausted.value = {}
        boardKey = key
        error.value = ''
        if (!picked) {
            picked = true
            active.value = smartColumn(cols)
            // Людина могла вже піти з дошки, поки йшла відповідь, — не тягнемо її назад.
            if (route.name === 'tasks-board') router.replace({ name: 'tasks-board', params: route.params, query: keepQuery({ col: active.value }) })
        }
        // Задачу відкрили з посилання: зліва — колонка, де вона є.
        if (openId.value && !cols[active.value].some((t) => t.id === openId.value)) {
            const home = COLUMNS.find((c) => cols[c.key].some((t) => t.id === openId.value))
            if (home) active.value = home.key
        }
        void nextTick(moreVisible)
    } catch (e) {
        if (seq === request) error.value = session.handle(e)
    }
}

/** Свіжа сторінка + те, що було догорнуто далі неї (без задач, які вже є у свіжій). */
function mergeTail(fresh: TaskItem[], before: TaskItem[]): TaskItem[] {
    if (before.length <= fresh.length) return fresh
    const seen = new Set(fresh.map((t) => t.id))
    return [...fresh, ...before.slice(fresh.length).filter((t) => !seen.has(t.id))]
}

// --- догортання колонок ---
const loadingMore = ref<Partial<Record<Column, boolean>>>({})
/**
 * Колонка, де догортання не додало жодної нової задачі (задача з хвоста стрибнула вгору
 * й зсунула сторінки, або total застарів), — до наступного оновлення дошки більше не просимо,
 * інакше мітка лишається видимою і запити йдуть по колу.
 */
const exhausted = ref<Partial<Record<Column, boolean>>>({})
const visibleEnds = new Set<Column>()
/** Своя мітка й свій спостерігач на колонку: на десктопі корінь — прокрутка колонки (rootMargin працює). */
const ends = new Map<Column, { el: Element; observer: IntersectionObserver }>()

const hasMore = (key: Column) => !!board.value && !!totals.value && board.value[key].length < Math.min(totals.value[key], MAX)
const capped = (key: Column) => !!board.value && !!totals.value && board.value[key].length >= MAX && totals.value[key] > MAX

async function loadMore(key: Column) {
    if (!board.value || loadingMore.value[key] || exhausted.value[key] || !hasMore(key)) return
    const seq = request
    const key0 = boardKey
    loadingMore.value = { ...loadingMore.value, [key]: true }
    try {
        const page = await tasksApi.boardColumn(key, board.value[key].length, q.value.trim(), label.value)
        // Дошку тим часом перезавантажили (інший фільтр чи автооновлення) — сторінка застаріла.
        if (seq !== request || key0 !== boardKey || !board.value || !totals.value) return
        const seen = new Set(board.value[key].map((t) => t.id))
        const added = page.items.filter((t) => !seen.has(t.id))
        board.value = { ...board.value, [key]: [...board.value[key], ...added] }
        totals.value = { ...totals.value, [key]: page.total }
        if (!added.length) {
            exhausted.value = { ...exhausted.value, [key]: true }
            return
        }
    } catch (e) {
        error.value = session.handle(e)
        return
    } finally {
        loadingMore.value = { ...loadingMore.value, [key]: false }
    }
    // Мітка все ще видно (високий екран) — ще сторінку.
    await nextTick()
    if (visibleEnds.has(key)) void loadMore(key)
}

function moreVisible() {
    for (const key of visibleEnds) void loadMore(key)
}

function unwatchEnd(key: Column) {
    ends.get(key)?.observer.disconnect()
    ends.delete(key)
    visibleEnds.delete(key)
}

function watchEnd(key: Column, el: unknown) {
    // Vue кличе ref з null і при кожному перерендері (потім — з тим самим елементом), і коли
    // v-if прибрав мітку. Прибираємо спостерігача лише якщо мітки справді вже немає в документі.
    if (!(el instanceof Element)) {
        void nextTick(() => {
            const end = ends.get(key)
            if (end && !end.el.isConnected) unwatchEnd(key)
        })
        return
    }
    if (ends.get(key)?.el === el) return
    unwatchEnd(key)
    // Десктоп: колонка гортається сама — корінь вона, і запас 300px підтягує наперед.
    // Телефон: гортається сторінка — корінь екран.
    const body = el.closest('.p-col-body')
    const root = body && /(auto|scroll)/.test(getComputedStyle(body).overflowY) ? body : null
    const observer = new IntersectionObserver(
        (entries) => {
            for (const entry of entries) {
                if (entry.isIntersecting) {
                    visibleEnds.add(key)
                    void loadMore(key)
                } else visibleEnds.delete(key)
            }
        },
        { root, rootMargin: '0px 0px 300px 0px' },
    )
    observer.observe(el)
    ends.set(key, { el, observer })
}

function keepQuery(extra: Record<string, string | undefined> = {}) {
    const query: Record<string, string> = {}
    for (const [k, v] of Object.entries({ ...route.query, ...extra })) {
        if (typeof v === 'string' && v !== '' && k !== 'find') query[k] = v
    }
    return query
}

function pick(key: Column) {
    active.value = key
    picked = true
    router.replace({ name: 'tasks-board', params: route.params, query: keepQuery({ col: key, view: undefined }) })
}

function open(id: number, column?: Column) {
    if (column) active.value = column
    picked = true
    const to = { name: 'tasks-board', params: { id }, query: keepQuery() }
    // Телефон: «назад» має повертати на дошку. Десктоп: гортаємо задачі, не засмічуючи історію.
    if (mobile.value || openId.value === null) router.push(to)
    else router.replace(to)
}

function close() {
    // Відкрили з дошки (push) — повертаємось «назад», щоб в історії не лишалось зайвих кроків.
    const back = (window.history.state as { back?: string } | null)?.back
    if (back && back.startsWith('/tasks/board') && !/\/tasks\/board\/\d/.test(back)) router.back()
    else router.replace({ name: 'tasks-board', query: keepQuery() })
}

/** Сусідня задача в активній колонці: ↑/↓ або K/J. */
function step(delta: number) {
    const list = activeList.value
    if (!list.length) return
    const i = list.findIndex((t) => t.id === openId.value)
    const next = list[Math.min(list.length - 1, Math.max(0, i < 0 ? 0 : i + delta))]
    if (next && next.id !== openId.value) open(next.id)
}

function onKey(e: KeyboardEvent) {
    const el = e.target as HTMLElement | null
    if (e.ctrlKey || e.metaKey || e.altKey || e.defaultPrevented) return
    // Відкритий файл (?f=) сам обробляє Esc і стрілки.
    if (route.query.f) return
    if (el && (el.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(el.tagName))) {
        if (e.key === 'Escape' && el === filter.value) el.blur()
        return
    }
    if (!openId.value) return
    // Стрілки — лише коли фокус у списку зліва (інакше ними гортають чат); J/K — будь-де.
    const inList = !!el?.closest('.p-board-left')
    if (e.key === 'Escape') close()
    else if ((e.key === 'ArrowDown' && inList) || e.key === 'j' || e.key === 'о') {
        if (!e.repeat) step(1)
    } else if ((e.key === 'ArrowUp' && inList) || e.key === 'k' || e.key === 'л') {
        if (!e.repeat) step(-1)
    } else return
    e.preventDefault()
}

/** Що ми самі щойно записали в ?q= — не повертаємо це в поле (людина могла вже надрукувати далі). */
let pushedQ: string | null = null
watch(q, () => {
    window.clearTimeout(debounce)
    debounce = window.setTimeout(() => {
        // Фільтр живе в адресі (?q=): переживає автооновлення сторінки й «Назад».
        if (route.name === 'tasks-board' && (route.query.q ?? '') !== q.value) {
            pushedQ = q.value
            router.replace({ name: 'tasks-board', params: route.params, query: keepQuery({ q: q.value || undefined }) })
        }
        void load()
    }, 300)
})
watch(label, load)
watch(
    () => [route.query.col, route.query.view],
    () => {
        const col = fromQuery()
        if (col) {
            active.value = col
            picked = true
        }
    },
)
watch(
    () => route.query.find,
    async (find) => {
        if (find !== '1') return
        await nextTick()
        filter.value?.focus()
    },
    { immediate: true },
)
watch(
    () => route.query.q,
    (value) => {
        const own = pushedQ !== null && (value ?? '') === pushedQ
        pushedQ = null
        if (!own && typeof value === 'string' && value !== q.value) q.value = value
    },
)

// Телефон: дошка під задачею лише схована — повертаємо прокрутку, де була.
let savedY = 0
let reread: number | undefined
watch(
    openId,
    async (now, before) => {
        if (mobile.value) {
            if (now && !before) savedY = window.scrollY
            if (!now && before) {
                await nextTick()
                window.scrollTo(0, savedY)
            }
            if (now) window.scrollTo(0, 0)
        } else if (now) {
            await nextTick()
            const card = document.querySelector<HTMLElement>(`.p-board-left .p-col.on [data-task="${now}"]`)
            card?.scrollIntoView({ block: 'nearest' })
            // Фокус іде за виділенням, щоб не світились дві картки (клікнута й поточна).
            if (card && document.activeElement instanceof HTMLElement && document.activeElement.closest('.p-board-left')) card.focus({ preventScroll: true })
        }
        // Відкрита задача стає прочитаною — оновимо «+N» на картках.
        window.clearTimeout(reread)
        if (now) reread = window.setTimeout(load, 1500)
    },
    { flush: 'pre' },
)

// З Mercure — за подією задачі (+ раз на хвилину), без нього — кожні 20 с.
useLiveRefresh(() => load(), { pollMs: 20000, match: (e) => e.subject.type === 'task', debounceMs: 600 })
onMounted(() => {
    load()
    window.addEventListener('keydown', onKey)
    window.addEventListener(TASK_SAVED, load)
})
onBeforeUnmount(() => {
    for (const key of [...ends.keys()]) unwatchEnd(key)
    window.clearTimeout(reread)
    window.clearTimeout(debounce)
    window.removeEventListener('keydown', onKey)
    window.removeEventListener(TASK_SAVED, load)
})
</script>

<template>
    <div class="p-board" :class="{ split: openId !== null }">
        <div class="p-board-left">
            <div class="p-board-bar">
                <label class="p-filter">
                    <Icon name="search" :size="16" />
                    <input ref="filter" v-model="q" data-board-filter type="search" placeholder="Фільтр: назва, клієнт, №" aria-label="Фільтр задач" />
                </label>
                <div v-if="store.meta" class="p-chips">
                    <button
                        v-for="l in store.meta.labels"
                        :key="l.id"
                        type="button"
                        class="p-chip"
                        :class="{ on: label === l.id }"
                        :style="label === l.id ? { background: l.color, borderColor: l.color } : {}"
                        :aria-pressed="label === l.id"
                        @click="label = label === l.id ? null : l.id"
                    >
                        <span class="dot" :style="{ background: label === l.id ? '#fff' : l.color }" />
                        {{ l.name }}
                    </button>
                </div>
                <router-link
                    v-if="store.meta?.me.can.deleteTasks"
                    :to="{ name: 'tasks-trash' }"
                    class="p-icon-btn"
                    title="Кошик задач (30 днів)"
                    aria-label="Кошик задач"
                    data-testid="tasks-trash-link"
                >
                    <Icon name="trash" :size="18" />
                </router-link>
                <router-link :to="{ name: 'tasks-new' }" class="p-btn primary p-new">
                    <Icon name="plus" :size="18" :stroke="2.2" />
                    <span>Нова задача</span>
                </router-link>
            </div>

            <div v-if="error" class="t-error">{{ error }}</div>

            <div class="p-coltabs" role="tablist" aria-label="Колонки">
                <button
                    v-for="c in COLUMNS"
                    :key="c.key"
                    type="button"
                    role="tab"
                    :aria-selected="active === c.key"
                    :class="{ on: active === c.key }"
                    :style="{ '--col': c.color }"
                    @click="pick(c.key)"
                >
                    {{ c.title }}
                    <span class="n">{{ totals ? totals[c.key] : '·' }}</span>
                    <span v-if="unreadIn(c.key)" class="u" :title="unreadIn(c.key) + ' непрочитаних'">{{ unreadIn(c.key) }}</span>
                </button>
            </div>

            <div class="p-cols">
                <section v-for="c in COLUMNS" :key="c.key" class="p-col" :class="{ on: active === c.key }" :style="{ '--col': c.color }">
                    <header class="p-col-head">
                        <span class="name">{{ c.title }}</span>
                        <span v-if="board && unreadIn(c.key)" class="u">+{{ unreadIn(c.key) }}</span>
                        <span class="n">{{ totals ? totals[c.key] : '' }}</span>
                    </header>
                    <div class="p-col-body">
                        <template v-if="board">
                            <TaskCard v-for="t in board[c.key]" :key="t.id" :task="t" :show-status="c.status" :selected="t.id === openId" @open="open($event, c.key)" />
                            <div v-if="!board[c.key].length" class="p-empty">{{ c.empty }}</div>
                            <template v-else-if="totals && totals[c.key] > board[c.key].length">
                                <div v-if="hasMore(c.key) && !exhausted[c.key]" :ref="(el) => watchEnd(c.key, el)" class="p-col-end" data-testid="board-more">
                                    {{ loadingMore[c.key] ? 'Завантажуємо…' : 'Завантажено ' + board[c.key].length + ' з ' + totals[c.key] }}
                                </div>
                                <div v-else-if="hasMore(c.key)" class="p-col-end">Завантажено {{ board[c.key].length }} з {{ totals[c.key] }}</div>
                                <div v-else-if="capped(c.key)" class="p-col-end">
                                    Показано {{ board[c.key].length }} з {{ totals[c.key] }} — решту знайдіть фільтром угорі або в «Пошуку».
                                </div>
                            </template>
                        </template>
                        <template v-else>
                            <div v-for="i in 3" :key="i" class="p-skel" />
                        </template>
                    </div>
                </section>
            </div>
        </div>

        <div v-if="openId !== null" class="p-board-right">
            <!-- key: при переході на іншу задачу — чистий стан (поле вводу, опитування, нотатка рішення). -->
            <TaskView :id="String(openId)" :key="openId" embedded @close="close" />
        </div>
    </div>
</template>
