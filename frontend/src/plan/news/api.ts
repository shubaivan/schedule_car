import { call } from '../../app/api'

/** «Що нового» — оголошення для всіх (/api/plan/news). */
export interface NewsItem {
    id: number
    title: string
    body: string
    publishedAt: string | null
}

export interface NewsAdminItem extends NewsItem {
    draft: boolean
    /** Скільки людей уже закрили. */
    seen: number
    /** Скільки всього людей у «Плані». */
    people: number
}

const BASE = '/api/plan/news'
const WRITE = { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
const write = <T>(url: string, method: string, body: unknown = {}) => call<T>(url, { method, headers: WRITE, body: JSON.stringify(body) })

export const newsApi = {
    current: () => call<{ item: NewsItem | null }>(`${BASE}/current`),
    seen: (id: number) => write<{ seen: boolean }>(`${BASE}/${id}/seen`, 'POST'),
    list: () => call<{ items: NewsAdminItem[] }>(BASE),
    create: (title: string, body: string) => write<{ id: number }>(BASE, 'POST', { title, body }),
    update: (id: number, title: string, body: string) => write<{ id: number }>(`${BASE}/${id}`, 'PATCH', { title, body }),
    publish: (id: number) => write<{ id: number }>(`${BASE}/${id}/publish`, 'POST'),
    remove: (id: number) => write<{ deleted: boolean }>(`${BASE}/${id}`, 'DELETE'),
}

/** Текст оголошення: абзаци через порожній рядок, рядки «• …» / «- …» — список. */
export type NewsBlock = { kind: 'p'; text: string } | { kind: 'ul'; items: string[] }
export function blocks(body: string): NewsBlock[] {
    const out: NewsBlock[] = []
    for (const part of body.split(/\n\s*\n/)) {
        const lines = part
            .split('\n')
            .map((l) => l.trim())
            .filter(Boolean)
        if (!lines.length) continue
        if (lines.every((l) => /^[•\-–*]\s*/.test(l))) out.push({ kind: 'ul', items: lines.map((l) => l.replace(/^[•\-–*]\s*/, '')) })
        else out.push({ kind: 'p', text: lines.join('\n') })
    }
    return out
}
