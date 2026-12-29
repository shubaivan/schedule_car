import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router'
import './routes'
import { supplyRoutes } from '../modules/supply/routes'
import { fleetRoutes } from '../modules/fleet/routes'
import { tasksRoutes } from '../modules/tasks/routes'
import { adminRoutes } from '../modules/admin/routes'
import { notificationsRoutes } from '../modules/notifications/routes'
import { planRoutes } from '../modules/plan/routes'
import { filesRoutes } from '../modules/files/routes'
import { warehouseRoutes } from '../modules/warehouse/routes'
import { counterpartiesRoutes } from '../modules/counterparties/routes'
import { pricesRoutes } from '../modules/prices/routes'
import { zvyazokRoutes } from '../modules/zvyazok/routes'

/**
 * Лише збирає маршрути модулів. Кожен модуль (і кожен потік «Плану») тримає свої
 * маршрути у власному `modules/<модуль>/routes.ts` — так паралельні гілки не
 * конфліктують у цьому файлі. Новий модуль: експортуй масив і додай його сюди.
 */
const modules: RouteRecordRaw[][] = [
    supplyRoutes,
    fleetRoutes,
    tasksRoutes,
    planRoutes,
    filesRoutes,
    warehouseRoutes,
    counterpartiesRoutes,
    pricesRoutes,
    zvyazokRoutes,
    adminRoutes,
    notificationsRoutes,
]

export const router = createRouter({
    history: createWebHistory('/crm/'),
    routes: [
        ...modules.flat(),
        // Невідома адреса — на головну. Завжди останнім.
        { path: '/:pathMatch(.*)*', redirect: '/' },
    ],
})
