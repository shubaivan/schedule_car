import type { RouteRecordRaw } from 'vue-router'

const PricesPage = () => import('./PricesPage.vue')

const plan = { shell: 'plan' as const }

/** «Ціни конкурентів»: вкладка й фільтри — в адресі (/prices/missing?category=…), «Назад» повертає той самий зріз. */
export const pricesRoutes: RouteRecordRaw[] = [
    { path: '/prices/:tab(compare|missing|sources)?', name: 'prices', component: PricesPage, meta: { ...plan, title: 'Ціни конкурентів' } },
]
