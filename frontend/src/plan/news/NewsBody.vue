<script setup lang="ts">
import { computed } from 'vue'
import { blocks } from './api'

/** Текст оголошення без HTML: абзаци й список «• …». */
const props = defineProps<{ body: string }>()
const parts = computed(() => blocks(props.body))
</script>

<template>
    <div class="p-news-body">
        <template v-for="(b, i) in parts" :key="i">
            <p v-if="b.kind === 'p'">{{ b.text }}</p>
            <ul v-else>
                <li v-for="(li, j) in b.items" :key="j">{{ li }}</li>
            </ul>
        </template>
    </div>
</template>
