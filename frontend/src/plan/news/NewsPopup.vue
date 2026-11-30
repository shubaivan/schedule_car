<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import NewsBody from './NewsBody.vue'
import { newsApi, type NewsItem } from './api'
import { useHistoryLayer } from '../useHistoryLayer'
import './news.css'

/**
 * «Що нового» (Олександр 26.11): один раз після відкриття «Плану» — найсвіжіше оголошення,
 * якого людина ще не закрила. Картка зверху поверх сторінки, але не модалка (правило «Плану»):
 * сторінка під нею працює. «Зрозуміло», ✕, Esc чи «Назад» на телефоні — закрито назавжди
 * (і все старіше теж). Немає оголошення чи помилка мережі — нічого не показуємо.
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
    // Esc закриває саме картку, а не ще й відкриту під нею задачу.
    if (e.key !== 'Escape') return
    e.stopImmediatePropagation()
    e.preventDefault()
    close()
}
function release() {
    window.removeEventListener('keydown', onKey, true)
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
    <div v-if="visible && item" class="p-news-dock" data-testid="news-popup">
        <section class="p-news" role="region" aria-live="polite" aria-labelledby="p-news-title">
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
