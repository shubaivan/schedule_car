import { call, SessionExpired } from '../../app/api'

export interface PriceSource {
    code: string
    title: string
    kind: 'crawl' | 'import'
    url: string | null
    snapshot: { id: number; at: string; items: number; fileName: string | null; note: string | null } | null
    lastError: { at: string; note: string | null } | null
}

export interface PriceCell {
    name: string
    price: number
    diff: number | null
    level: 'exact' | 'base' | 'approx'
    levelLabel: string
    variants: number
    url: string | null
    review: boolean
    confirmed: boolean
    rejected: boolean
}

export interface PriceRow {
    key: string
    group: string
    name: string
    price: number
    kind: 'zbv' | 'beton' | 'mortar'
    cells: Record<string, PriceCell>
}

export interface MissingItem {
    source: string
    sourceTitle: string
    category: string
    name: string
    price: number
    unit: string
    url: string | null
}

export interface PricesData {
    configured: boolean
    ourDates: { zbv?: string; beton?: string }
    sources: PriceSource[]
    groups: string[]
    rows: PriceRow[]
    missing: MissingItem[]
    stats: Record<string, { exact: number; base: number; approx: number; none: number; review: number; cheaper: number }>
}

export interface PriceSnapshotRow {
    id: number
    source: string
    at: string
    status: 'running' | 'ok' | 'failed'
    statusLabel: string
    items: number
    fileName: string | null
    note: string | null
    by: string | null
}

export type Verdict = 'confirm' | 'reject' | 'reset'

/** Записи несуть X-Requested-With — без нього сервер їх не приймає (як склад і контрагенти). */
async function send<T>(url: string, body: BodyInit, json: boolean): Promise<T> {
    const response = await fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...(json ? { 'Content-Type': 'application/json' } : {}) },
        body,
    })
    const payload = await response.json().catch(() => null)
    if (response.status === 401) throw new SessionExpired()
    if (!response.ok) throw new Error(payload?.error ?? `Помилка ${response.status}`)
    return payload as T
}

const BASE = '/api/plan/prices'

export const pricesApi = {
    load: () => call<PricesData>(BASE),
    snapshots: () => call<{ items: PriceSnapshotRow[] }>(BASE + '/snapshots'),
    decide: (source: string, key: string, verdict: Verdict, name?: string) =>
        send<{ ok: boolean }>(BASE + '/decisions', JSON.stringify({ source, key, verdict, name: name ?? '' }), true),
    upload: (source: string, file: File) => {
        const form = new FormData()
        form.append('source', source)
        form.append('file', file)
        return send<{ snapshot: number; items: number }>(BASE + '/import', form, false)
    },
    exportUrl: (params: Record<string, string>) => {
        const search = new URLSearchParams(Object.entries(params).filter(([, v]) => v !== ''))
        const s = search.toString()
        return BASE + '/export' + (s ? '?' + s : '')
    },
}

/** 24650 → «24 650 ₴». */
export function money(value: number): string {
    return value.toLocaleString('uk-UA', { maximumFractionDigits: 2 }) + ' ₴'
}

/** −8.3 → «−8,3 %», 0.4 → «+0,4 %». */
export function percent(value: number | null): string {
    if (value === null) return '—'
    const sign = value > 0 ? '+' : value < 0 ? '−' : ''
    return sign + Math.abs(value).toLocaleString('uk-UA', { maximumFractionDigits: 1 }) + ' %'
}

export function accessError(e: unknown): string {
    if (e instanceof SessionExpired || !(e instanceof Error)) return ''
    if (/\b403\b|Access Denied/i.test(e.message)) return 'Ціни конкурентів бачать лише директор і економіст. Якщо вам потрібен доступ — попросіть адміністратора.'
    if (/\b404\b/.test(e.message)) return 'На цьому стенді розділу цін немає.'
    return ''
}
