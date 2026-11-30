<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import NewsBody from './NewsBody.vue'
import { newsApi, type NewsItem } from './api'
import { useHistoryLayer } from '../useHistoryLayer'
import './news.css'

/**
 * «Що нового» (Олександр 26.11): один раз після відкриття «Плану» — найсвіжіше оголошення,
 * якого людина ще не закрила. «Зрозуміло», ✕, Esc, клік повз чи «Назад» на телефоні — закрито
 * назавжди (і все старіше теж). Поки відкрите — клавіші сторінки під ним не спрацьовують.
 * Немає оголошення чи помилка мережі — нічого не показуємо.
 */
const item = ref<NewsItem | null>(null)
const ok = ref<HTMLButtonElement | null>(null)
const open = ref(false)
// Телефон: «Назад» закриває віконце, а не сторінку під ним.
useHistoryLayer(open)
watch(open, (now) => !now && item.value && close())

const visible = computed(() => open.value && item.value !== null)

onMounted(async () => {
    try {
        item.value = (await newsApi.current()).item
        if (!item.value) return
        open.value = true
        window.addEventListener('keydown', onKey, true)
        document.documentElement.classList.add('p-news-lock')
        await nextTick()
        // Людина вже щось друкує — фокус не забираємо.
        const typing = document.activeElement instanceof HTMLInputElement || document.activeElement instanceof HTMLTextAreaElement
        if (!typing) ok.value?.focus()
    } catch {
        /* стенд без «Плану» (404) або мережа — без оголошення */
    }
})
onBeforeUnmount(release)

function onKey(e: KeyboardEvent) {
    if (e.key === 'Tab') return
    // Ні Esc, ні гарячі клавіші «Плану» не доходять до сторінки під віконцем.
    e.stopImmediatePropagation()
    if (e.key === 'Escape') {
        e.preventDefault()
        close()
    }
}
function release() {
    window.removeEventListener('keydown', onKey, true)
    document.documentElement.classList.remove('p-news-lock')
}
function close() {
    const shown = item.value
    if (!shown) return
    item.value = null
    open.value = false
    release()
    void newsApi.seen(shown.id).catch(() => undefined)
}
</script>

<template>
    <div v-if="visible && item" class="p-news-back" data-testid="news-popup" @click.self="close">
        <section class="p-news" role="dialog" aria-modal="true" aria-labelledby="p-news-title">
            <header>
                <span class="p-news-tag">Що нового</span>
                <button type="button" class="p-news-x" aria-label="Закрити" @click="close">✕</button>
            </header>
            <h2 id="p-news-title">{{ item.title }}</h2>
            <NewsBody :body="item.body" />
            <footer>
                <button ref="ok" type="button" class="t-btn primary" data-testid="news-ok" @click="close">Зрозуміло</button>
            </footer>
        </section>
    </div>
</template>
