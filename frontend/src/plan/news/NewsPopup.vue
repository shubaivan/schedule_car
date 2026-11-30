<script setup lang="ts">
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import NewsBody from './NewsBody.vue'
import { newsApi, type NewsItem } from './api'
import './news.css'

/**
 * «Що нового» (Олександр 26.11): один раз після відкриття «Плану» — найсвіжіше оголошення,
 * якого людина ще не закрила. «Зрозуміло», ✕, Esc чи клік повз — закрито назавжди
 * (і все старіше теж). Немає — нічого не показуємо; помилка мережі — теж тиша.
 */
const item = ref<NewsItem | null>(null)
const ok = ref<HTMLButtonElement | null>(null)

onMounted(async () => {
    try {
        item.value = (await newsApi.current()).item
        if (item.value) {
            document.addEventListener('keydown', onKey)
            await nextTick()
            ok.value?.focus()
        }
    } catch {
        /* стенд без «Плану» (404) або мережа — без оголошення */
    }
})
onBeforeUnmount(() => document.removeEventListener('keydown', onKey))

function onKey(e: KeyboardEvent) {
    if (e.key === 'Escape') close()
}
function close() {
    const shown = item.value
    if (!shown) return
    item.value = null
    document.removeEventListener('keydown', onKey)
    void newsApi.seen(shown.id).catch(() => undefined)
}
</script>

<template>
    <div v-if="item" class="p-news-back" data-testid="news-popup" @click.self="close">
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
