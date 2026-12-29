<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useSession } from '../../app/store'
import { notify } from '../../plan/undo'
import { formatDateTime } from '../../shared/format'
import Icon from '../tasks/shell/Icon.vue'
import { accessError, money, percent, pricesApi, type PriceCell, type PriceRow, type PricesData, type PriceSnapshotRow, type Verdict } from './api'
import './prices.css'

/**
 * «Ціни конкурентів» (Олександр 28.12): наша ціна ↔ Ковальська (сайт, щотижня) і
 * Укрфрівел (лише файл прайсу), різниця у %, позиції конкурентів, яких немає в нас.
 * Неточні збіги (марка без хвоста, бетон з іншими F/W) економіст підтверджує або відхиляє.
 * Бачать директор, економіст і суперадмін (prices.view).
 */
const session = useSession()
const route = useRoute()
const router = useRouter()

type Tab = 'compare' | 'missing' | 'sources'
const str = (v: unknown) => (typeof v === 'string' ? v : '')
const tab = computed<Tab>(() => (['missing', 'sources'].includes(str(route.params.tab)) ? (route.params.tab as Tab) : 'compare'))

const data = ref<PricesData | null>(null)
const history = ref<PriceSnapshotRow[]>([])
const loading = ref(false)
const error = ref('')
const denied = ref('')
const busy = ref('')
const q = ref(str(route.query.q))

/** Підсвітка: у конкурента дешевше на 5 % і більше — червоним, дорожче — зеленим. */
const CHEAPER = -5

function setQuery(patch: Record<string, string>) {
    const query: Record<string, string> = {}
    for (const [k, v] of Object.entries({ ...route.query, ...patch })) if (typeof v === 'string' && v !== '') query[k] = v
    router.replace({ name: 'prices', params: route.params, query })
}
function go(t: Tab) {
    router.replace({ name: 'prices', params: { tab: t === 'compare' ? '' : t }, query: t === tab.value ? route.query : {} })
}

async function load() {
    loading.value = true
    try {
        data.value = await pricesApi.load()
        error.value = ''
    } catch (e) {
        denied.value = accessError(e)
        if (!denied.value) error.value = session.handle(e)
    } finally {
        loading.value = false
    }
}
async function loadHistory() {
    try {
        history.value = (await pricesApi.snapshots()).items
    } catch (e) {
        if (!accessError(e)) error.value = session.handle(e)
    }
}

const sources = computed(() => data.value?.sources ?? [])
const ourDatesLine = computed(() => {
    const d = data.value?.ourDates
    if (!d?.zbv) return ''
    return `Наш прайс ЗБВ від ${d.zbv}` + (d.beton ? `, бетон від ${d.beton}` : '') + '.'
})

function snapshotLine(s: { at: string; items: number; fileName: string | null }): string {
    return `У порівнянні: ${formatDateTime(s.at)}, ${s.items} позицій` + (s.fileName ? `, файл «${s.fileName}»` : '') + '.'
}
const withPrices = computed(() => sources.value.filter((s) => s.snapshot !== null))
const group = computed(() => str(route.query.group))
const only = computed(() => str(route.query.only))
const sortBy = computed(() => str(route.query.sort))
const needle = computed(() => q.value.trim().toLowerCase())

const rows = computed<PriceRow[]>(() => {
    let list = (data.value?.rows ?? []).filter((r) => (!group.value || r.group === group.value) && (!needle.value || r.name.toLowerCase().includes(needle.value)))
    const cells = (r: PriceRow) => Object.values(r.cells)
    if (only.value === 'review') list = list.filter((r) => cells(r).some((c) => c.review))
    else if (only.value === 'cheaper') list = list.filter((r) => cells(r).some((c) => c.diff !== null && c.diff <= CHEAPER))
    if (sortBy.value.startsWith('diff:')) {
        const code = sortBy.value.slice(5)
        const v = (r: PriceRow) => r.cells[code]?.diff ?? Number.POSITIVE_INFINITY
        list = [...list].sort((a, b) => v(a) - v(b))
    }
    return list
})

const category = computed(() => str(route.query.category))
const missingSource = computed(() => str(route.query.source))
const categories = computed(() => [...new Set((data.value?.missing ?? []).filter((m) => !missingSource.value || m.source === missingSource.value).map((m) => m.category))].sort())
const missing = computed(() =>
    (data.value?.missing ?? []).filter(
        (m) =>
            (!missingSource.value || m.source === missingSource.value) &&
            (!category.value || m.category === category.value) &&
            (!needle.value || m.name.toLowerCase().includes(needle.value)),
    ),
)

const reviewCount = computed(() => Object.values(data.value?.stats ?? {}).reduce((n, s) => n + s.review, 0))
const exportHref = computed(() =>
    tab.value === 'missing' ? pricesApi.exportUrl({ view: 'missing', source: missingSource.value, category: category.value }) : pricesApi.exportUrl({ group: group.value }),
)

function tone(cell: PriceCell | undefined): string {
    if (!cell || cell.rejected || cell.diff === null) return ''
    if (cell.diff <= CHEAPER) return 'pr-cheaper'
    return cell.diff > 0 ? 'pr-dearer' : ''
}

async function decide(row: PriceRow, code: string, verdict: Verdict) {
    const cell = row.cells[code]
    if (!cell) return
    busy.value = row.key + code
    try {
        await pricesApi.decide(code, row.key, verdict, cell.name)
        await load()
        notify(verdict === 'confirm' ? 'Збіг підтверджено.' : verdict === 'reject' ? 'Пару прибрано з порівняння.' : 'Рішення скасовано.', {})
    } catch (e) {
        notify(e instanceof Error ? e.message : 'Не вдалося зберегти.', { tone: 'error' })
    } finally {
        busy.value = ''
    }
}

async function upload(code: string, event: Event) {
    const input = event.target as HTMLInputElement
    const file = input.files?.[0]
    if (!file) return
    busy.value = 'upload:' + code
    try {
        const r = await pricesApi.upload(code, file)
        notify(`Прайс завантажено: ${r.items} позицій.`, {})
        await Promise.all([load(), loadHistory()])
    } catch (e) {
        notify(e instanceof Error ? e.message : 'Не вдалося завантажити файл.', { tone: 'error' })
    } finally {
        busy.value = ''
        input.value = ''
    }
}

let debounce: number | undefined
watch(q, (v) => {
    window.clearTimeout(debounce)
    debounce = window.setTimeout(() => setQuery({ q: v.trim() }), 300)
})
watch(tab, (t) => {
    if (t === 'sources' && !history.value.length) loadHistory()
})

onMounted(() => {
    load()
    if (tab.value === 'sources') loadHistory()
})
</script>

<template>
    <div v-if="denied" class="p-profile p-placeholder">
        <section class="p-card">
            <div class="p-placeholder-ico"><Icon name="tag" :size="28" /></div>
            <h2>Ціни конкурентів</h2>
            <p class="p-muted">{{ denied }}</p>
        </section>
    </div>
    <div v-else class="pr-page" data-testid="prices-page">
        <header class="pr-head">
            <h1>Ціни конкурентів</h1>
            <nav class="pr-tabs" role="tablist" aria-label="Розділи цін">
                <button type="button" role="tab" :class="{ on: tab === 'compare' }" :aria-selected="tab === 'compare'" @click="go('compare')">
                    Порівняння
                    <span v-if="reviewCount" class="pr-count" title="Збіги, які треба перевірити">{{ reviewCount }}</span>
                </button>
                <button type="button" role="tab" :class="{ on: tab === 'missing' }" :aria-selected="tab === 'missing'" @click="go('missing')">
                    Немає в нас · {{ data?.missing.length ?? 0 }}
                </button>
                <button type="button" role="tab" :class="{ on: tab === 'sources' }" :aria-selected="tab === 'sources'" @click="go('sources')">Джерела й файли</button>
            </nav>
        </header>

        <p class="pr-status">
            <span v-if="data?.ourDates.zbv">{{ ourDatesLine }}</span>
            <span v-for="s in sources" :key="s.code">
                {{ s.title }}:
                <template v-if="s.snapshot">{{ formatDateTime(s.snapshot.at) }}, {{ s.snapshot.items }} поз.</template>
                <template v-else>{{ s.kind === 'import' ? 'прайс ще не завантажено' : 'ще не збирали' }}</template>
                <b v-if="s.lastError" class="pr-err" :title="s.lastError.note ?? ''">останній збір — помилка</b>
            </span>
        </p>

        <p v-if="error" class="t-error" role="alert">{{ error }}</p>
        <p v-if="data && !data.configured" class="pr-note pr-warn">Наш прайс не підключено (PLAN_OUR_PRICES_DIR) — порівнювати нема з чим.</p>

        <template v-if="tab === 'compare'">
            <div class="pr-bar">
                <label class="p-filter">
                    <Icon name="search" :size="16" />
                    <input v-model="q" type="search" placeholder="Назва, марка" aria-label="Пошук позиції" />
                </label>
                <select class="t-input" :value="group" aria-label="Група" @change="setQuery({ group: ($event.target as HTMLSelectElement).value })">
                    <option value="">Усі групи</option>
                    <option v-for="g in data?.groups ?? []" :key="g" :value="g">{{ g }}</option>
                </select>
                <div class="pr-chips" role="group" aria-label="Показати">
                    <button type="button" class="p-chip" :class="{ on: !only }" @click="setQuery({ only: '' })">Усі</button>
                    <button type="button" class="p-chip" :class="{ on: only === 'cheaper' }" @click="setQuery({ only: 'cheaper' })">У них дешевше на 5 %+</button>
                    <button type="button" class="p-chip" :class="{ on: only === 'review' }" @click="setQuery({ only: 'review' })">Перевірити збіг</button>
                </div>
                <a class="p-btn pr-export" :href="exportHref" download>Експорт CSV</a>
            </div>

            <div class="pr-scroll">
                <table class="pr-table pr-cmp">
                    <thead>
                        <tr>
                            <th class="pr-name">Назва</th>
                            <th class="pr-num">Наша ціна</th>
                            <template v-for="s in withPrices" :key="s.code">
                                <th class="pr-num pr-src">{{ s.title }}</th>
                                <th class="pr-num">
                                    <button
                                        type="button"
                                        class="pr-sort"
                                        :class="{ on: sortBy === 'diff:' + s.code }"
                                        :title="'Сортувати за різницею: ' + s.title"
                                        @click="setQuery({ sort: sortBy === 'diff:' + s.code ? '' : 'diff:' + s.code })"
                                    >
                                        Різниця
                                    </button>
                                </th>
                            </template>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in rows" :key="r.key" :data-row="r.name">
                            <td class="pr-name">
                                <b>{{ r.name }}</b>
                                <small>{{ r.group }}</small>
                            </td>
                            <td class="pr-num">{{ money(r.price) }}</td>
                            <template v-for="s in withPrices" :key="s.code">
                                <td class="pr-num pr-src" :class="tone(r.cells[s.code])" :data-src="s.title">
                                    <template v-if="r.cells[s.code] && !r.cells[s.code]!.rejected">
                                        {{ money(r.cells[s.code]!.price) }}
                                        <small>
                                            <a v-if="r.cells[s.code]!.url" :href="r.cells[s.code]!.url!" target="_blank" rel="noopener noreferrer">{{ r.cells[s.code]!.name }}</a>
                                            <template v-else>{{ r.cells[s.code]!.name }}</template>
                                            <template v-if="r.cells[s.code]!.variants">(+{{ r.cells[s.code]!.variants }} вар.)</template>
                                        </small>
                                        <span class="pr-level" :class="['pr-' + r.cells[s.code]!.level, { 'pr-ok': r.cells[s.code]!.confirmed }]">
                                            {{ r.cells[s.code]!.confirmed ? 'підтверджено' : r.cells[s.code]!.levelLabel }}
                                        </span>
                                        <span v-if="r.cells[s.code]!.review" class="pr-actions">
                                            <button type="button" :disabled="busy === r.key + s.code" title="Так, це той самий виріб" @click="decide(r, s.code, 'confirm')">
                                                <Icon name="check" :size="14" />
                                                той самий
                                            </button>
                                            <button type="button" :disabled="busy === r.key + s.code" title="Інший виріб — не порівнювати" @click="decide(r, s.code, 'reject')">
                                                <Icon name="x" :size="14" />
                                                інший
                                            </button>
                                        </span>
                                        <button v-else-if="r.cells[s.code]!.confirmed" type="button" class="pr-undo" @click="decide(r, s.code, 'reset')">скасувати</button>
                                    </template>
                                    <template v-else-if="r.cells[s.code]?.rejected">
                                        <span class="p-muted">не порівнюється</span>
                                        <button type="button" class="pr-undo" @click="decide(r, s.code, 'reset')">повернути</button>
                                    </template>
                                    <span v-else class="p-muted">—</span>
                                </td>
                                <td class="pr-num pr-diff" :class="tone(r.cells[s.code])">{{ r.cells[s.code]?.rejected ? '—' : percent(r.cells[s.code]?.diff ?? null) }}</td>
                            </template>
                        </tr>
                    </tbody>
                </table>
                <p v-if="!loading && data && !rows.length" class="p-empty">За цим фільтром позицій немає.</p>
                <p v-if="!loading && data && !withPrices.length" class="p-empty">
                    Цін конкурентів ще немає: Ковальська збирається щопонеділка, прайс Укрфрівел — у «Джерела й файли».
                </p>
                <template v-if="loading && !data">
                    <div v-for="i in 6" :key="i" class="p-skel" />
                </template>
            </div>
            <p class="pr-note">
                «за маркою» — та сама марка й розмір, але інший літерний хвіст (у нас, напр., 8АТVт — попередньо напружена): армування може відрізнятися. «приблизно» — бетон з
                іншими F/W або розчин з іншою рухливістю. Ціни конкурентів — роздрібні з їхніх сайтів (ПДВ, доставка й регіон можуть відрізнятися).
            </p>
        </template>

        <template v-else-if="tab === 'missing'">
            <div class="pr-bar">
                <label class="p-filter">
                    <Icon name="search" :size="16" />
                    <input v-model="q" type="search" placeholder="Назва" aria-label="Пошук позиції" />
                </label>
                <select class="t-input" :value="missingSource" aria-label="Конкурент" @change="setQuery({ source: ($event.target as HTMLSelectElement).value, category: '' })">
                    <option value="">Усі конкуренти</option>
                    <option v-for="s in withPrices" :key="s.code" :value="s.code">{{ s.title }}</option>
                </select>
                <select class="t-input" :value="category" aria-label="Категорія" @change="setQuery({ category: ($event.target as HTMLSelectElement).value })">
                    <option value="">Усі категорії</option>
                    <option v-for="c in categories" :key="c" :value="c">{{ c }}</option>
                </select>
                <a class="p-btn pr-export" :href="exportHref" download>Експорт CSV</a>
            </div>
            <div class="pr-scroll">
                <table class="pr-table">
                    <thead>
                        <tr>
                            <th>Конкурент</th>
                            <th>Категорія</th>
                            <th class="pr-name">Назва</th>
                            <th class="pr-num">Ціна</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(m, i) in missing" :key="m.source + i">
                            <td>{{ m.sourceTitle }}</td>
                            <td class="p-muted">{{ m.category || '—' }}</td>
                            <td class="pr-name">
                                <a v-if="m.url" :href="m.url" target="_blank" rel="noopener noreferrer">{{ m.name }}</a>
                                <template v-else>{{ m.name }}</template>
                            </td>
                            <td class="pr-num">
                                {{ money(m.price) }}
                                <small v-if="m.unit">/ {{ m.unit }}</small>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <p v-if="!loading && data && !missing.length" class="p-empty">Нічого не знайдено.</p>
            </div>
        </template>

        <template v-else>
            <section v-for="s in sources" :key="s.code" class="pr-card">
                <h2>
                    {{ s.title }}
                    <a v-if="s.url" :href="s.url" target="_blank" rel="noopener noreferrer" class="p-muted">{{ s.url.replace('https://', '') }}</a>
                </h2>
                <p v-if="s.kind === 'crawl'" class="pr-note">
                    Ціни з публічних сторінок каталогу збираються автоматично щопонеділка зранку: лише дозволені robots.txt сторінки, один запит на 3–4 секунди.
                </p>
                <template v-else>
                    <p class="pr-note">
                        Сайт закритий від автоматичного читання, тож ціни беремо лише з їхнього прайсу. Завантажте файл .xlsx або .csv: у першому рядку мають бути стовпці «Назва» і
                        «Ціна» (за бажанням «Категорія», «Од.»). Новий файл замінює попередній у порівнянні, старі лишаються в історії.
                    </p>
                    <label class="p-btn primary pr-upload" :class="{ busy: busy === 'upload:' + s.code }">
                        <Icon name="clip" :size="16" />
                        {{ busy === 'upload:' + s.code ? 'Завантажую…' : 'Завантажити прайс' }}
                        <input type="file" accept=".xlsx,.csv" :disabled="!!busy" @change="upload(s.code, $event)" />
                    </label>
                </template>
                <p v-if="s.snapshot" class="pr-note">{{ snapshotLine(s.snapshot) }}</p>
                <p v-if="s.snapshot?.note" class="pr-note pr-warn">{{ s.snapshot.note }}</p>
                <p v-if="s.lastError" class="pr-note pr-warn">Останній збір {{ formatDateTime(s.lastError.at) }} не вдався: {{ s.lastError.note }}. У таблиці — попередні ціни.</p>
            </section>
            <section class="pr-card">
                <h2>Історія</h2>
                <table class="pr-table">
                    <tbody>
                        <tr v-for="h in history" :key="h.id">
                            <td>{{ formatDateTime(h.at) }}</td>
                            <td>{{ h.source }}</td>
                            <td :class="{ 'pr-err': h.status === 'failed' }">{{ h.statusLabel }}</td>
                            <td class="pr-num">{{ h.items }}</td>
                            <td class="p-muted">{{ h.fileName ?? (h.by ? h.by : 'автоматично') }}</td>
                        </tr>
                    </tbody>
                </table>
                <p v-if="!history.length" class="p-empty">Ще нічого не збирали.</p>
            </section>
        </template>
    </div>
</template>
