import type { RouteRecordRaw } from 'vue-router'

// Адмін-розділ «Плану» — журнал аудиту суперадміна; окремий шматок, решті він не потрібен.
const AuditPage = () => import('./AuditPage.vue')
const JoinRequestsPage = () => import('./JoinRequestsPage.vue')
const RolesPage = () => import('./RolesPage.vue')
const NewsPage = () => import('./NewsPage.vue')

const plan = { shell: 'plan' as const }

export const adminRoutes: RouteRecordRaw[] = [
    { path: '/admin', name: 'admin', redirect: { name: 'admin-audit' } },
    // Подія — окремий маршрут (не модалка): на десктопі праворуч від журналу, на телефоні на весь екран.
    // Фільтри й сторінка журналу — у ?query, тож «Назад» повертає той самий зріз.
    { path: '/admin/audit/:id(\\d+)?', name: 'admin-audit', component: AuditPage, meta: { ...plan, title: 'Журнал аудиту' } },
    // Заявки на приєднання з бота: список і картка заявки — маршрути, не модалки.
    { path: '/admin/join/:id(\\d+)?', name: 'admin-join', component: JoinRequestsPage, meta: { ...plan, title: 'Заявки на приєднання' } },
    // «Що нового»: оголошення для всіх (суперадмін пише й публікує).
    { path: '/admin/news', name: 'admin-news', component: NewsPage, meta: { ...plan, title: 'Що нового' } },
    // Ролі й доступ: хто яку роль має, що кожна роль може, суперадміни, історія змін.
    { path: '/admin/roles/:tab(people|matrix|super|history)?', name: 'admin-roles', component: RolesPage, meta: { ...plan, title: 'Ролі й доступ' } },
]
