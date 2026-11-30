<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useSession } from '../../app/store'
import NewsBody from '../../plan/news/NewsBody.vue'
import { newsApi, type NewsAdminItem } from '../../plan/news/api'
import '../../plan/news/news.css'

/**
 * «Що нового» для суперадміна: написати чернетку, подивитись, як виглядатиме,
 * опублікувати — і всі побачать її один раз при наступному відкритті «Плану».
 * Опубліковане можна поправити (хто вже закрив — удруге не побачить), видалити — лише чернетку.
 */
const session = useSession()
const items = ref<NewsAdminItem[]>([])
const error = ref('')
const editing = ref<number | null>(null)
const title = ref('')
const body = ref('')
const preview = ref(false)
const busy = ref(false)
const confirmPublish = ref<number | null>(null)
const confirmDelete = ref<number | null>(null)

async function load() {
    try {
        items.value = (await newsApi.list()).items
        error.value = ''
    } catch (e) {
        error.value = session.handle(e)
    }
}
onMounted(load)

function edit(n: NewsAdminItem) {
    editing.value = n.id
    title.value = n.title
    body.value = n.body
    preview.value = false
    window.scrollTo({ top: 0, behavior: 'smooth' })
}
function reset() {
    editing.value = null
    title.value = ''
    body.value = ''
    preview.value = false
}
async function save() {
    if (busy.value) return
    busy.value = true
    try {
        if (editing.value) await newsApi.update(editing.value, title.value, body.value)
        else await newsApi.create(title.value, body.value)
        reset()
        await load()
    } catch (e) {
        error.value = session.handle(e)
    } finally {
        busy.value = false
    }
}
/** Без діалогів: перший клік — «Точно всім?», другий — публікує. */
async function publish(n: NewsAdminItem) {
    if (confirmPublish.value !== n.id) {
        confirmPublish.value = n.id
        window.setTimeout(() => confirmPublish.value === n.id && (confirmPublish.value = null), 5000)
        return
    }
    confirmPublish.value = null
    try {
        await newsApi.publish(n.id)
        await load()
    } catch (e) {
        error.value = session.handle(e)
    }
}
async function remove(n: NewsAdminItem) {
    if (confirmDelete.value !== n.id) {
        confirmDelete.value = n.id
        window.setTimeout(() => confirmDelete.value === n.id && (confirmDelete.value = null), 4000)
        return
    }
    confirmDelete.value = null
    try {
        await newsApi.remove(n.id)
        if (editing.value === n.id) reset()
        await load()
    } catch (e) {
        error.value = session.handle(e)
    }
}
const when = (iso: string | null) => (iso ? new Date(iso).toLocaleString('uk-UA', { day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit' }) : '')
</script>

<template>
    <div class="p-news-admin">
        <h1>Що нового</h1>
        <p class="p-news-hint">Оголошення про нові можливості й виправлення. Після «Опублікувати» кожен побачить його один раз — віконцем при наступному відкритті «Плану».</p>
        <p v-if="error" class="t-error">{{ error }}</p>

        <form class="p-news-form" data-testid="news-form" @submit.prevent="save">
            <b>{{ editing ? 'Правка оголошення' : 'Нове оголошення' }}</b>
            <input v-model="title" maxlength="120" placeholder="Заголовок, напр. «Тепер можна змінити своє повідомлення»" aria-label="Заголовок" data-testid="news-title" />
            <textarea v-model="body" maxlength="4000" placeholder="Текст. Порожній рядок — новий абзац; рядки з «• » — список." aria-label="Текст" data-testid="news-body" />
            <div v-if="preview && title && body" class="p-news" data-testid="news-preview">
                <span class="p-news-tag">Що нового</span>
                <h2>{{ title }}</h2>
                <NewsBody :body="body" />
            </div>
            <div class="row">
                <button type="submit" class="t-btn primary" :disabled="busy || !title.trim() || !body.trim()" data-testid="news-save">
                    {{ editing ? 'Зберегти' : 'Зберегти чернетку' }}
                </button>
                <button type="button" class="t-btn ghost" :disabled="!title.trim() || !body.trim()" @click="preview = !preview">
                    {{ preview ? 'Сховати' : 'Як побачать люди' }}
                </button>
                <button v-if="editing" type="button" class="t-btn ghost" @click="reset">Скасувати</button>
            </div>
        </form>

        <ul class="p-news-list" data-testid="news-list">
            <li v-for="n in items" :key="n.id">
                <h3>{{ n.title }}</h3>
                <div class="p-news-meta">
                    <span v-if="n.draft" class="p-news-draft">Чернетка</span>
                    <template v-else>Опубліковано {{ when(n.publishedAt) }} · закрили {{ n.seen }} з {{ n.people }}</template>
                </div>
                <NewsBody :body="n.body" />
                <div class="row">
                    <button type="button" class="t-btn small ghost" @click="edit(n)">Змінити</button>
                    <button
                        v-if="n.draft"
                        type="button"
                        class="t-btn small primary"
                        :disabled="editing === n.id"
                        :title="editing === n.id ? 'Спершу збережіть правку' : undefined"
                        :data-testid="'news-publish-' + n.id"
                        @click="publish(n)"
                    >
                        {{ confirmPublish === n.id ? 'Точно показати всім?' : 'Опублікувати' }}
                    </button>
                    <button v-if="n.draft" type="button" class="t-btn small ghost" @click="remove(n)">
                        {{ confirmDelete === n.id ? 'Точно видалити?' : 'Видалити' }}
                    </button>
                </div>
            </li>
            <li v-if="!items.length && !error" class="p-news-hint">Оголошень ще немає.</li>
        </ul>
    </div>
</template>
