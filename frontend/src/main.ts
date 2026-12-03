import { createApp } from 'vue'
import { createPinia } from 'pinia'
import App from './App.vue'
import { router } from './app/router'
import { installStaleChunkRecovery } from './app/staleChunks'
import { installIdleReload } from './app/idleReload'
import { installAttention } from './app/attention'
import { installFileDropGuard } from './plan/fileDrop'
import './shared/styles.css'
import { applyTheme } from './modules/tasks/shell/theme'

// Тема «Плану» — до першого кадру, щоб «Завантаження…» не блимало іншим кольором.
applyTheme()

// Стара вкладка після деплою: зниклий лінивий файл → одне перезавантаження (див. staleChunks.ts).
installStaleChunkRecovery(router)

// Чи людина біля екрана (для «прочитано») — до першого запиту задачі.
installAttention()

// Файл, кинутий повз зону для файлів, не відкривається замість «Плану» (див. fileDrop.ts).
installFileDropGuard()

createApp(App).use(createPinia()).use(router).mount('#app')

// Сторінка відкрита весь день: 10 хв без дій — тихе перезавантаження, якщо нічого не втратимо (див. idleReload.ts).
installIdleReload()
