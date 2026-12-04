<script setup lang="ts">
import PersonName from '../../plan/PersonName.vue'
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import type { Attachment } from './api'
import { extClass, pagesLabel } from './files'
import SharePanel from '../../plan/SharePanel.vue'
import { fileTypeOf } from '../../plan/files'
import { useHistoryLayer } from '../../plan/useHistoryLayer'
import { typing } from '../../plan/layers'
import Icon from './shell/Icon.vue'
import { clampZoom, stepZoom, wheelFactor, zoomLabel } from './viewerZoom'

/**
 * Перегляд файлів задачі на весь екран: фото — лайтбокс зі свайпом,
 * PDF і офісні — сторінки одна під одною (як у читалці), решта — скачати.
 * Гортається по всіх файлах задачі; Esc закриває, ←/→ — сусідні.
 *
 * Не модалка: відкритий файл живе в адресі (?f=… або /files/:id), тож «Назад»
 * закриває переглядач. change — показано інший файл (сторінка оновлює ?f= без нового кроку історії).
 *
 * «Поділитися» — панель праворуч (на телефоні — на весь екран поверх файлу) у тій самій
 * читалці; на телефоні вона — свій крок історії (useHistoryLayer), «Назад» згортає її.
 * Файли задач, заявок і складу — тип береться з самого Attachment (fileTypeOf).
 *
 * «Повернути» ⟲/⟳ (клавіші R / Shift+R) — поворот на 90° фото або всіх сторінок PDF.
 * Кут свій для кожного файлу; кут показаного файлу — в адресі ?rot=<id>:<градуси>
 * (replace, без нового кроку історії), тож оновлення сторінки й «Назад»/«Вперед» його тримають.
 *
 * Масштаб (Олександр 23.11 — дрібний шрифт на кресленнях): кнопки −/100%/+ (клавіші −, +, 0),
 * коліщатко (фото — просто коліщатко, PDF — Ctrl/⌘ + коліщатко, щоб звичайне гортало сторінки),
 * щипок на телефоні; збільшене тягнеться мишею, на телефоні — пальцем. 100% = «вмістити».
 * Збільшені сторінки PDF довантажуються у високій якості (?hd=1), фото — оригіналом.
 * «Друк» — PDF (офісні вже перетворені на PDF) або фото з урахуванням повороту.
 */
// noShare — файли не з задач/заявок/складу (Звʼязок): посилань «Поділитися» для них немає.
const props = defineProps<{ files: Attachment[]; startId: number; shareOpen?: boolean; noShare?: boolean }>()
const emit = defineEmits<{ close: []; change: [id: number] }>()
const route = useRoute()
const router = useRouter()

const index = ref(
    Math.max(
        0,
        props.files.findIndex((f) => f.id === props.startId),
    ),
)
const file = computed(() => props.files[index.value])
const sharing = ref(false)
useHistoryLayer(sharing)
const driveUrl = computed(() => (file.value as Attachment & { driveUrl?: string | null }).driveUrl ?? null)
const pages = computed(() => (file.value?.urls.page && file.value.pages ? Array.from({ length: file.value.pages }, (_, i) => i + 1) : []))

// --- поворот ---
const rotations = reactive<Record<number, number>>({})
const ROT_RE = /^(\d+):(0|90|180|270)$/
const fromUrl = ROT_RE.exec(String(route.query.rot ?? ''))
if (fromUrl) rotations[Number(fromUrl[1])] = Number(fromUrl[2])
const rotation = computed(() => (file.value ? (rotations[file.value.id] ?? 0) : 0))
const sideways = computed(() => rotation.value % 180 !== 0)
const canRotate = computed(() => !!file.value && ((file.value.kind === 'image' && !!file.value.urls.view) || pages.value.length > 0))

function rotate(step: 1 | -1) {
    if (!canRotate.value) return
    const id = file.value.id
    const deg = (rotation.value + step * 90 + 360) % 360
    rotations[id] = deg
    void router.replace({ query: { ...route.query, rot: deg ? `${id}:${deg}` : undefined } })
}

// Співвідношення сторін сторінок PDF (ширина / висота): поки сторінка не завантажилась —
// з даних файлу або A4; для бокового повороту коробка сторінки міняє сторони.
const ratios = reactive<Record<string, number>>({})
const baseRatio = computed(() => (file.value?.width && file.value.height ? file.value.width / file.value.height : 0.7071))
function pageLoaded(n: number, e: Event) {
    const img = e.target as HTMLImageElement
    if (img.naturalWidth && img.naturalHeight) ratios[`${file.value.id}:${n}`] = img.naturalWidth / img.naturalHeight
    pageReady[pageKey(n)] = true
    const px = Math.max(img.naturalWidth, img.naturalHeight)
    if (!px) return
    // Просили велику, а сервер поки віддав звичайну (велика малюється у фоні) — спробуємо ще.
    // Порівнюємо зі звичайною сторінкою: обрізані таблиці Excel бувають і менші за 2000 px.
    if (!isHdSrc(img.src)) normalPx[pageKey(n)] = px
    else if (px < (normalPx[pageKey(n)] ? normalPx[pageKey(n)] * 1.5 : HD_MIN_PX)) retryHd(n)
}
function pageStyle(n: number) {
    return { '--r': String(ratios[`${file.value.id}:${n}`] ?? baseRatio.value), '--rot': `${rotation.value}deg` }
}

// --- масштаб ---
const scale = ref(1)
const scrollEl = ref<HTMLElement | null>(null)
const box = reactive({ w: 0, h: 0 })
const measure = (el: HTMLElement) => {
    box.w = el.clientWidth
    box.h = el.clientHeight
}
const resizeObserver = typeof ResizeObserver === 'undefined' ? null : new ResizeObserver((entries) => entries.forEach((e) => measure(e.target as HTMLElement)))
watch(scrollEl, (el, old) => {
    if (old) resizeObserver?.unobserve(old)
    if (el) {
        resizeObserver?.observe(el)
        measure(el)
    }
})

const isImage = computed(() => !!file.value && file.value.kind === 'image' && !!file.value.urls.view)
const canZoom = computed(() => isImage.value || pages.value.length > 0)

/**
 * Новий масштаб; точка (x, y) області перегляду лишається під пальцем/курсором.
 * Якір — сторінка (або фото) під точкою: її частка до й після зміни розміру однакова,
 * тож відступи, центрування й підписи сторінок не зсувають картинку.
 */
function anchorOf(el: HTMLElement, py: number): HTMLElement | null {
    const items = Array.from(el.querySelectorAll<HTMLElement>('.pagebox, .zbox'))
    let best: HTMLElement | null = null
    let dist = Infinity
    for (const item of items) {
        const r = item.getBoundingClientRect()
        const d = py < r.top ? r.top - py : py > r.bottom ? py - r.bottom : 0
        if (d < dist) {
            dist = d
            best = item
        }
        if (d === 0) break
    }
    return best
}
async function setScale(next: number, x?: number, y?: number) {
    const el = scrollEl.value
    next = clampZoom(next)
    if (Math.abs(next - scale.value) < 0.0001) return
    if (!el) {
        scale.value = next
        return
    }
    const view = el.getBoundingClientRect()
    const px = view.left + (x ?? el.clientWidth / 2)
    const py = view.top + (y ?? el.clientHeight / 2)
    const anchor = anchorOf(el, py)
    const before = anchor?.getBoundingClientRect()
    scale.value = next
    await nextTick()
    if (!anchor || !before || !before.width || !before.height) return
    const after = anchor.getBoundingClientRect()
    el.scrollLeft += after.left + ((px - before.left) / before.width) * after.width - px
    el.scrollTop += after.top + ((py - before.top) / before.height) * after.height - py
}
const zoomStep = (dir: 1 | -1) => void setScale(stepZoom(scale.value, dir))
const zoomReset = () => void setScale(1)

// Фото: розмір під область перегляду (100% = вмістити, не більше за саме фото), далі × масштаб.
// Боком — коробка з поміняними сторонами, фото в ній повернуте по центру.
const natural = reactive<Record<number, { w: number; h: number }>>({})
const layout = computed(() => {
    const n = file.value ? natural[file.value.id] : undefined
    if (!n || !box.w || !box.h) return null
    const side = sideways.value
    const fit = Math.min(box.w / (side ? n.h : n.w), box.h / (side ? n.w : n.h), 1)
    const w = n.w * fit * scale.value
    const h = n.h * fit * scale.value
    return { w, h, bw: side ? h : w, bh: side ? w : h }
})
const pannable = computed(() => {
    if (isImage.value) return !!layout.value && (layout.value.bw > box.w + 1 || layout.value.bh > box.h + 1)
    return pages.value.length > 0 && scale.value > 1.01
})

// Висока якість — коли збільшене вже ширше за звичайне превʼю (раз увімкнули — тримаємо для файлу).
const IMAGE_INLINE = ['image/jpeg', 'image/png', 'image/gif', 'image/webp']
const hd = reactive<Record<number, boolean>>({})
watch([scale, () => box.w, layout], () => {
    const f = file.value
    if (!f || hd[f.id] || scale.value <= 1.01) return
    const dpr = window.devicePixelRatio || 1
    if (pages.value.length) {
        if (Math.min(900, box.w - 24) * scale.value * dpr > 1700) hd[f.id] = true
    } else if (isImage.value && IMAGE_INLINE.includes(f.mime) && layout.value) {
        const n = natural[f.id]
        if (n && (f.width ?? 0) > n.w * 1.1 && layout.value.w * dpr > n.w * 1.1) hd[f.id] = true
    }
})
const imageSrc = computed(() => (file.value && hd[file.value.id] ? file.value.urls.inline : (file.value?.urls.view ?? '')))
// Велика сторінка — лише для сторінок, які зараз на екрані (не для сусідніх, що довантажились
// ліниво): на сервері кожна — кілька секунд pdftoppm. Раз узяту велику тримаємо.
// Не вдалась (помилка завантаження) — лишається звичайна.
const inView = reactive(new Set<number>())
const hdPages = reactive<Record<string, 'on' | 'failed'>>({})
const pageKey = (n: number) => `${file.value.id}:${n}`
const pageObserver =
    typeof IntersectionObserver === 'undefined'
        ? null
        : new IntersectionObserver((entries) => {
              for (const e of entries) {
                  const n = Number((e.target as HTMLElement).dataset.page)
                  if (e.isIntersecting) inView.add(n)
                  else inView.delete(n)
              }
          })
watch(
    [scrollEl, () => pages.value.length],
    async () => {
        pageObserver?.disconnect()
        inView.clear()
        await nextTick()
        scrollEl.value?.querySelectorAll<HTMLElement>('.pagebox[data-page]').forEach((el) => pageObserver?.observe(el))
    },
    { flush: 'post' },
)
watch([() => (file.value ? hd[file.value.id] : false), () => [...inView]], ([on]) => {
    if (!on) return
    for (const n of inView) if (!hdPages[pageKey(n)]) hdPages[pageKey(n)] = 'on'
})
/**
 * Сторінки великих PDF малює фоновий воркер; поки сторінки ще немає, сервер відповідає 503
 * («ще готується») — пробуємо знову за кілька секунд (r= — щоб браузер не взяв відповідь із кешу).
 * Велика (hd) ще не готова — сервер віддає звичайну; пробуємо кілька разів, далі лишаємо звичайну.
 */
const PAGE_RETRY_MS = 3000
const PAGE_RETRIES = 40
const HD_RETRY_MS = 5000
const HD_RETRIES = 24
const HD_MIN_PX = 2000
/** Найбільша сторона звичайної сторінки — щоб відрізнити справжню велику від тимчасової заміни. */
const normalPx: Record<string, number> = {}
const pageTries = reactive<Record<string, number>>({})
const pageReady = reactive<Record<string, boolean>>({})
/** Сервер сказав «ще готується» — одразу показуємо підпис, а не биту картинку. */
const pageWaiting = reactive<Record<string, boolean>>({})
const hdTries = reactive<Record<string, number>>({})
const retryTimers = new Set<number>()
const isHdSrc = (src: string) => /[?&]hd=1(&|$)/.test(src)
function later(ms: number, run: () => void) {
    const t = window.setTimeout(() => {
        retryTimers.delete(t)
        run()
    }, ms)
    retryTimers.add(t)
}
onBeforeUnmount(() => retryTimers.forEach((t) => window.clearTimeout(t)))
function retryHd(n: number) {
    const key = pageKey(n)
    const tries = hdTries[key] ?? 0
    if (tries >= HD_RETRIES) {
        hdPages[key] = 'failed'
        return
    }
    later(HD_RETRY_MS, () => {
        if (hdPages[key] === 'on') hdTries[key] = tries + 1
    })
}
const pageSrc = (n: number) => {
    const key = pageKey(n)
    const hdOn = hdPages[key] === 'on'
    const params = new URLSearchParams()
    if (hdOn) params.set('hd', '1')
    const tries = hdOn ? hdTries[key] : pageTries[key]
    if (tries) params.set('r', String(tries))
    const q = params.toString()
    return (file.value.urls.page ?? '') + n + (q ? '?' + q : '')
}
const pageRendering = (n: number) => pageWaiting[pageKey(n)] === true && !pageReady[pageKey(n)]
function pageError(n: number, e: Event) {
    const key = pageKey(n)
    if (isHdSrc((e.target as HTMLImageElement).src)) {
        // Навіть звичайної сторінки ще немає — підпис «готуємо», а не бита картинка.
        pageWaiting[key] = true
        retryHd(n)
        return
    }
    const tries = pageTries[key] ?? 0
    if (tries >= PAGE_RETRIES) {
        pageWaiting[key] = false
        return
    }
    pageWaiting[key] = true
    later(PAGE_RETRY_MS, () => (pageTries[key] = tries + 1))
}
function imageLoaded(e: Event) {
    const img = e.target as HTMLImageElement
    // Розмір беремо зі звичайного превʼю: оригінал більший, але масштаб рахуємо від превʼю.
    if (!hd[file.value.id] && img.naturalWidth && img.naturalHeight) natural[file.value.id] = { w: img.naturalWidth, h: img.naturalHeight }
}

function point(e: { clientX: number; clientY: number }): [number, number] {
    const r = scrollEl.value?.getBoundingClientRect()
    return r ? [e.clientX - r.left, e.clientY - r.top] : [0, 0]
}

function onWheel(e: WheelEvent) {
    if (!canZoom.value) return
    if (!isImage.value && !e.ctrlKey && !e.metaKey) return
    e.preventDefault()
    void setScale(scale.value * wheelFactor(e), ...point(e))
}

// Тягнути збільшене мишею. Клік після перетягування не закриває переглядач і не міняє масштаб.
let drag: { x: number; y: number; sl: number; st: number; moved: boolean } | null = null
const dragging = ref(false)
let afterDrag = false
function panStart(e: PointerEvent) {
    afterDrag = false
    const el = scrollEl.value
    if (e.pointerType !== 'mouse' || e.button !== 0 || !pannable.value || !el) return
    drag = { x: e.clientX, y: e.clientY, sl: el.scrollLeft, st: el.scrollTop, moved: false }
    window.addEventListener('pointermove', panMove)
    window.addEventListener('pointerup', panEnd)
    e.preventDefault()
}
function panMove(e: PointerEvent) {
    const el = scrollEl.value
    if (!drag || !el) return
    const dx = e.clientX - drag.x
    const dy = e.clientY - drag.y
    if (!drag.moved && Math.abs(dx) + Math.abs(dy) > 4) {
        drag.moved = true
        dragging.value = true
    }
    el.scrollLeft = drag.sl - dx
    el.scrollTop = drag.st - dy
}
function panEnd() {
    window.removeEventListener('pointermove', panMove)
    window.removeEventListener('pointerup', panEnd)
    afterDrag = !!drag?.moved
    drag = null
    dragging.value = false
}
function backdropClick() {
    if (!afterDrag) emit('close')
    afterDrag = false
}
function imageClick(e: MouseEvent) {
    if (afterDrag) {
        afterDrag = false
        return
    }
    if (scale.value > 1.01) zoomReset()
    else void setScale(2, ...point(e))
}

// Щипок двома пальцями (браузеру щипок тут заборонено через touch-action).
let pinch: { d: number; z: number } | null = null
let pinched = false
let pinchFrame = 0
const spread = (t: TouchList) => Math.hypot(t[0].clientX - t[1].clientX, t[0].clientY - t[1].clientY)
function pinchStart(e: TouchEvent) {
    if (e.touches.length === 1) pinched = false
    if (e.touches.length !== 2 || !canZoom.value) return
    pinch = { d: spread(e.touches) || 1, z: scale.value }
    pinched = true
}
function pinchMove(e: TouchEvent) {
    if (!pinch || e.touches.length < 2) return
    e.preventDefault()
    const z = (pinch.z * spread(e.touches)) / pinch.d
    const mid = point({ clientX: (e.touches[0].clientX + e.touches[1].clientX) / 2, clientY: (e.touches[0].clientY + e.touches[1].clientY) / 2 })
    cancelAnimationFrame(pinchFrame)
    pinchFrame = requestAnimationFrame(() => void setScale(z, ...mid))
}
function pinchEnd(e: TouchEvent) {
    if (e.touches.length < 2) pinch = null
}

// --- друк ---
const printUrl = computed(() => file.value?.urls.print ?? (file.value?.kind === 'pdf' ? file.value.urls.inline : null))
const canPrint = computed(() => !!printUrl.value || isImage.value)
let printFrame: HTMLIFrameElement | null = null
let printBlob = ''
function freshFrame(): HTMLIFrameElement {
    printFrame?.remove()
    if (printBlob) URL.revokeObjectURL(printBlob)
    printBlob = ''
    printFrame = document.createElement('iframe')
    printFrame.className = 't-print-frame'
    printFrame.setAttribute('aria-hidden', 'true')
    printFrame.tabIndex = -1
    document.body.appendChild(printFrame)
    return printFrame
}
function printIn(frame: HTMLIFrameElement, fallback: string) {
    // Без focus() на фрейм: інакше після діалогу друку Esc і ←/→ ловить фрейм, а не переглядач.
    try {
        frame.contentWindow?.print()
    } catch {
        window.open(fallback, '_blank', 'noopener')
    }
}
/** Фото для друку: оригінал (або превʼю), повернуте так, як його зараз видно. */
async function rotatedImage(src: string, deg: number): Promise<string> {
    if (!deg) return src
    const img = new Image()
    img.src = src
    await img.decode()
    const side = deg % 180 !== 0
    const canvas = document.createElement('canvas')
    canvas.width = side ? img.naturalHeight : img.naturalWidth
    canvas.height = side ? img.naturalWidth : img.naturalHeight
    const ctx = canvas.getContext('2d')
    if (!ctx) return src
    ctx.translate(canvas.width / 2, canvas.height / 2)
    ctx.rotate((deg * Math.PI) / 180)
    ctx.drawImage(img, -img.naturalWidth / 2, -img.naturalHeight / 2)
    const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.92))
    return blob ? URL.createObjectURL(blob) : src
}
async function doPrint() {
    const f = file.value
    if (!f || !canPrint.value) return
    const original = IMAGE_INLINE.includes(f.mime) ? f.urls.inline : (f.urls.view ?? f.urls.inline)
    const url = printUrl.value ?? original
    // Телефон: друк із прихованого фрейму там ненадійний — відкриваємо файл, друк — з меню браузера.
    if (window.matchMedia('(pointer: coarse)').matches) {
        window.open(url, '_blank', 'noopener')
        return
    }
    const frame = freshFrame()
    if (printUrl.value) {
        frame.addEventListener('load', () => printIn(frame, url), { once: true })
        frame.src = url
        return
    }
    const doc = frame.contentDocument
    if (!doc) return
    doc.title = f.name
    const style = doc.createElement('style')
    style.textContent = '@page{margin:10mm}html,body{margin:0;height:100%}img{display:block;margin:0 auto;max-width:100%;max-height:100vh;object-fit:contain}'
    doc.head.appendChild(style)
    const src = await rotatedImage(new URL(original, window.location.href).href, rotation.value).catch(() => original)
    if (src.startsWith('blob:')) printBlob = src
    const img = doc.createElement('img')
    img.alt = f.name
    img.addEventListener('load', () => printIn(frame, url), { once: true })
    img.src = src
    doc.body.appendChild(img)
}

watch(index, () => {
    scale.value = 1
    sharing.value = false
    if (file.value && file.value.id !== props.startId) emit('change', file.value.id)
})
// «Назад»/«Вперед» між файлами — адреса змінилась, показуємо той файл.
watch(
    () => props.startId,
    (id) => {
        const i = props.files.findIndex((f) => f.id === id)
        if (i >= 0 && i !== index.value) index.value = i
    },
)

function go(step: number) {
    if (props.files.length < 2) return
    index.value = (index.value + step + props.files.length) % props.files.length
}

function onKey(e: KeyboardEvent) {
    if (e.key === 'Escape') {
        if (sharing.value) sharing.value = false
        else emit('close')
        return
    }
    if (typing(e.target)) return
    if (e.key === 'ArrowRight') go(1)
    if (e.key === 'ArrowLeft') go(-1)
    if (e.ctrlKey || e.metaKey || e.altKey) return
    if (e.key === 'r' || e.key === 'R' || e.code === 'KeyR') rotate(e.shiftKey ? -1 : 1)
    if (!canZoom.value) return
    if (e.key === '+' || e.key === '=') zoomStep(1)
    if (e.key === '-' || e.key === '_') zoomStep(-1)
    if (e.key === '0') zoomReset()
}

let touchX = 0
let touchY = 0
function touchStart(e: TouchEvent) {
    touchX = e.touches[0].clientX
    touchY = e.touches[0].clientY
}
function touchEnd(e: TouchEvent) {
    // Свайп між фото — лише коли фото не збільшене і це не був щипок.
    if (pages.value.length || pinched || scale.value > 1.01 || e.touches.length) return
    const dx = e.changedTouches[0].clientX - touchX
    const dy = e.changedTouches[0].clientY - touchY
    if (Math.abs(dx) > 60 && Math.abs(dx) > Math.abs(dy)) go(dx < 0 ? 1 : -1)
    else if (dy > 90 && Math.abs(dy) > Math.abs(dx)) emit('close')
}

onMounted(() => {
    // ?share=1 — відкрити панель уже ПІСЛЯ підписки useHistoryLayer: на телефоні вона
    // отримує свій крок історії, і «Назад» згортає її, а не закриває сторінку.
    if (props.shareOpen) sharing.value = true
    document.addEventListener('keydown', onKey)
    document.body.style.overflow = 'hidden'
})
onBeforeUnmount(() => {
    resizeObserver?.disconnect()
    pageObserver?.disconnect()
    panEnd()
    cancelAnimationFrame(pinchFrame)
    printFrame?.remove()
    if (printBlob) URL.revokeObjectURL(printBlob)
    document.removeEventListener('keydown', onKey)
    document.body.style.overflow = ''
})
</script>

<template>
    <div class="t-viewer" role="region" aria-label="Перегляд файлу" @click.self="emit('close')">
        <div class="t-viewer-bar">
            <div class="sp">
                <div class="name">{{ file.name }}</div>
                <div class="meta">
                    {{ file.sizeLabel }}
                    <template v-if="file.pages">· {{ pagesLabel(file.pages) }}</template>
                    <template v-if="file.uploadedBy">
                        ·
                        <PersonName :name="file.uploadedBy" />
                    </template>
                    <template v-if="files.length > 1">· {{ index + 1 }} з {{ files.length }}</template>
                </div>
            </div>
            <template v-if="canRotate">
                <button type="button" class="rot" title="Повернути ліворуч (Shift+R)" aria-label="Повернути ліворуч" @click="rotate(-1)">
                    ⟲
                    <span class="hide-sm">Повернути</span>
                </button>
                <button type="button" class="rot" title="Повернути праворуч (R)" aria-label="Повернути праворуч" @click="rotate(1)">
                    ⟳
                    <span class="hide-sm">Повернути</span>
                </button>
            </template>
            <button v-if="canPrint" type="button" class="print" title="Друк" aria-label="Друк" @click="doPrint">
                <Icon name="printer" :size="17" />
                <span class="hide-sm">Друк</span>
            </button>
            <!-- На телефоні «Друк» і так відкриває PDF у браузері — окрема кнопка там зайва. -->
            <a v-if="file.kind === 'pdf'" :href="file.urls.inline" target="_blank" rel="noopener" title="Відкрити у браузері" :class="{ 'hide-sm': canPrint }">
                <span class="show-sm" aria-hidden="true">⧉</span>
                <span class="hide-sm">Відкрити</span>
            </a>
            <a v-if="driveUrl" :href="driveUrl" target="_blank" rel="noopener noreferrer" class="hide-sm">Google Drive</a>
            <a :href="file.urls.download">
                ⬇
                <span class="hide-sm">Скачати</span>
            </a>
            <button v-if="!noShare" type="button" class="share" :class="{ on: sharing }" :aria-pressed="sharing" @click="sharing = !sharing">
                ↗
                <span class="hide-sm">Поділитися</span>
            </button>
            <button type="button" aria-label="Закрити" @click="emit('close')">✕</button>
        </div>

        <div class="t-viewer-body">
            <div class="t-viewer-stage" @touchstart.passive="touchStart" @touchend="touchEnd" @click.self="emit('close')">
                <button v-if="files.length > 1" class="t-nav prev" type="button" aria-label="Попередній" @click="go(-1)">‹</button>

                <div
                    v-if="isImage"
                    :key="file.id"
                    ref="scrollEl"
                    class="zoomer"
                    :class="{ pannable, dragging }"
                    data-testid="viewer-zoomer"
                    @click.self="backdropClick"
                    @wheel="onWheel"
                    @pointerdown="panStart"
                    @touchstart="pinchStart"
                    @touchmove="pinchMove"
                    @touchend="pinchEnd"
                    @touchcancel="pinchEnd"
                >
                    <div class="zbox" :style="layout ? { width: layout.bw + 'px', height: layout.bh + 'px' } : undefined" @click.self="backdropClick">
                        <img
                            :src="imageSrc"
                            :alt="file.name"
                            :class="{ sized: !!layout, in: scale > 1.01 }"
                            :style="
                                layout
                                    ? { width: layout.w + 'px', height: layout.h + 'px', transform: `translate(-50%, -50%) rotate(${rotation}deg)` }
                                    : { transform: rotation ? `rotate(${rotation}deg)` : undefined }
                            "
                            draggable="false"
                            @load="imageLoaded"
                            @click="imageClick"
                        />
                    </div>
                </div>

                <div
                    v-else-if="pages.length"
                    :key="'p' + file.id"
                    ref="scrollEl"
                    class="scroller"
                    :class="{ pannable, dragging }"
                    :style="{ '--z': String(scale) }"
                    data-testid="viewer-pages"
                    @click.self="backdropClick"
                    @wheel="onWheel"
                    @pointerdown="panStart"
                    @touchstart="pinchStart"
                    @touchmove="pinchMove"
                    @touchend="pinchEnd"
                    @touchcancel="pinchEnd"
                >
                    <template v-for="n in pages" :key="n">
                        <div
                            class="pagebox"
                            :class="{ sideways, rendering: pageRendering(n) }"
                            :style="pageStyle(n)"
                            :data-page="n"
                            :data-rendering="pageRendering(n) ? 'Готуємо сторінку…' : null"
                        >
                            <img
                                class="page"
                                :src="pageSrc(n)"
                                :alt="'Сторінка ' + n"
                                loading="lazy"
                                draggable="false"
                                @load="pageLoaded(n, $event)"
                                @error="pageError(n, $event)"
                            />
                        </div>
                        <div class="pg">{{ n }} / {{ pages.length }}</div>
                    </template>
                </div>

                <div v-else class="nopv">
                    <div class="big" :class="extClass(file)">{{ file.ext || 'FILE' }}</div>
                    <div v-if="file.preview === 'pending'">Готуємо превʼю…</div>
                    <div v-else>Для цього файлу перегляду немає — його можна скачати.</div>
                    <a class="t-btn primary" :href="file.urls.download">⬇ Скачати {{ file.sizeLabel }}</a>
                </div>

                <button v-if="files.length > 1" class="t-nav next" type="button" aria-label="Наступний" @click="go(1)">›</button>

                <div v-if="canZoom" class="t-zoom" role="group" aria-label="Масштаб">
                    <button type="button" title="Зменшити (−)" aria-label="Зменшити" :disabled="scale <= 0.501" @click="zoomStep(-1)">−</button>
                    <button type="button" class="pct" title="Вмістити (0)" aria-label="Вмістити на екран" data-testid="viewer-zoom-reset" @click="zoomReset">
                        {{ zoomLabel(scale) }}
                    </button>
                    <button type="button" title="Збільшити (+)" aria-label="Збільшити" :disabled="scale >= 7.999" @click="zoomStep(1)">+</button>
                </div>
            </div>
            <SharePanel
                v-if="sharing"
                :id="file.id"
                :key="'s' + file.id"
                :type="fileTypeOf(file)"
                :name="file.name"
                :mime="file.mime"
                :fetch-url="file.urls.inline"
                @close="sharing = false"
            />
        </div>

        <div v-if="files.length > 1" class="t-viewer-strip">
            <button v-for="(f, i) in files" :key="f.id" type="button" :class="{ on: i === index }" :title="f.name" @click="index = i">
                <img v-if="f.urls.thumb" :src="f.urls.thumb" alt="" />
                <span v-else class="ico" :class="extClass(f)">{{ f.ext }}</span>
            </button>
        </div>
    </div>
</template>

<style>
.t-viewer-body {
    flex: 1;
    min-height: 0;
    display: flex;
    position: relative;
}
.t-viewer-body > .t-viewer-stage {
    flex: 1;
    min-width: 0;
}
/* Поворот: сцена — контейнер, тож боком фото вписується за поміняними сторонами (cqw/cqh). */
.t-viewer-body > .t-viewer-stage {
    container-type: size;
}
/* Фото з масштабом: прокрутна область, коробка за розміром (auto-поля — центр без обрізання
   лівого краю, коли збільшене ширше за екран), фото в ній по центру з поворотом. */
.t-viewer-stage .zoomer {
    position: absolute;
    inset: 0;
    overflow: auto;
    display: flex;
    touch-action: pan-x pan-y;
    overscroll-behavior: contain;
}
.t-viewer-stage .zoomer .zbox {
    margin: auto;
    flex: none;
    position: relative;
}
.t-viewer-stage .zoomer img {
    display: block;
    max-width: 100cqw;
    max-height: 100cqh;
    user-select: none;
    cursor: zoom-in;
}
.t-viewer-stage .zoomer img.sized {
    position: absolute;
    left: 50%;
    top: 50%;
    max-width: none;
    max-height: none;
}
.t-viewer-stage .zoomer img.in {
    cursor: zoom-out;
}
.t-viewer-stage .pannable,
.t-viewer-stage .pannable img {
    cursor: grab;
}
.t-viewer-stage .dragging,
.t-viewer-stage .dragging img {
    cursor: grabbing;
}
/* Масштаб −/100%/+ — плашка внизу по центру області перегляду. */
.t-zoom {
    position: absolute;
    left: 50%;
    bottom: calc(14px + env(safe-area-inset-bottom, 0px));
    transform: translateX(-50%);
    display: flex;
    align-items: center;
    gap: 2px;
    padding: 3px;
    border-radius: 999px;
    background: rgba(20, 22, 28, 0.82);
    box-shadow: 0 4px 16px rgba(0, 0, 0, 0.45);
    z-index: 2;
}
.t-zoom button {
    color: #fff;
    background: transparent;
    border: 0;
    border-radius: 999px;
    min-width: 40px;
    height: 36px;
    font: inherit;
    font-size: 1.25rem;
    font-weight: 600;
    cursor: pointer;
}
.t-zoom button.pct {
    font-size: 0.85rem;
    min-width: 58px;
    font-variant-numeric: tabular-nums;
}
.t-zoom button:hover:not(:disabled) {
    background: rgba(255, 255, 255, 0.18);
}
.t-zoom button:disabled {
    opacity: 0.35;
    cursor: default;
}
.t-viewer-bar button.print {
    display: inline-flex;
    align-items: center;
    gap: 0.35rem;
}
.t-print-frame {
    position: fixed;
    right: 0;
    bottom: 0;
    width: 0;
    height: 0;
    border: 0;
    visibility: hidden;
}
/* Сторінка PDF у коробці: 0°/180° — як була; 90°/270° — коробка з поміняними сторонами,
   а сама сторінка (ширина = висота коробки) повернута по центру. */
.t-viewer-stage .scroller {
    align-items: flex-start;
    touch-action: pan-x pan-y;
    overscroll-behavior: contain;
}
.t-viewer-stage .scroller .pg {
    align-self: center;
}
.t-viewer-stage .scroller .pagebox {
    width: calc(min(900px, 100%) * var(--z, 1));
    max-width: none;
    margin: 0 auto;
    flex: none;
    position: relative;
}
.t-viewer-stage .scroller .pagebox img.page {
    display: block;
    width: 100%;
    transform: rotate(var(--rot, 0deg));
}
/* Коробка сторінки має висоту ще до завантаження: інакше всі «лінивi» сторінки видно одразу
   і браузер просить усі 90 сторінок альбому разом. */
.t-viewer-stage .scroller .pagebox:not(.sideways) {
    aspect-ratio: var(--r);
}
.t-viewer-stage .scroller .pagebox.rendering {
    background: rgb(255 255 255 / 6%);
}
.t-viewer-stage .scroller .pagebox.rendering img.page {
    visibility: hidden;
}
.t-viewer-stage .scroller .pagebox.rendering::after {
    content: attr(data-rendering);
    position: absolute;
    inset: 0;
    display: grid;
    place-items: center;
    color: rgb(255 255 255 / 70%);
    font-size: 14px;
}
.t-viewer-stage .scroller .pagebox.sideways {
    aspect-ratio: 1 / var(--r);
}
.t-viewer-stage .scroller .pagebox.sideways img.page {
    position: absolute;
    left: 50%;
    top: 50%;
    width: calc(100% * var(--r));
    max-width: none;
    transform: translate(-50%, -50%) rotate(var(--rot));
}
.t-viewer-bar button.share.on {
    background: rgba(255, 255, 255, 0.3);
}
.t-viewer-bar .show-sm {
    display: none;
}
@media (max-width: 760px) {
    .t-viewer-bar .hide-sm {
        display: none;
    }
    .t-viewer-bar .show-sm {
        display: inline;
    }
    /* Телефон: кнопки вужчі, щоб назві файлу лишалось місце. */
    .t-viewer-bar {
        gap: 0.4rem;
        padding: 0.5rem 0.6rem;
    }
    .t-viewer-bar a,
    .t-viewer-bar button {
        padding: 0.45rem 0.6rem;
    }
}
</style>
