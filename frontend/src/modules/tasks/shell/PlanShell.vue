<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Icon from './Icon.vue'
import { chronicleTarget, CHRONICLE_ROUTE, searchTarget, SEARCH_ROUTE } from './nav'
import { useSession } from '../../../app/store'
import { useChronicleCounts } from '../chronicle'
import NotificationBell from '../../../plan/notifications/NotificationBell.vue'
import NotificationsHost from '../../../plan/notifications/NotificationsHost.vue'
import NewsPopup from '../../../plan/news/NewsPopup.vue'
import PresenceIndicator from '../../../plan/PresenceIndicator.vue'
import { presenceSection, usePresence } from '../../../plan/presence'
import { typing } from '../../../plan/layers'
import { canEditWarehouse, canManageRoles, canSeeAdmin, canSeeSupply, canSeeTasks, canSeeWarehouse } from '../../admin/access'
import { WAREHOUSE_FULLSCREEN, WAREHOUSE_SPLIT } from '../../warehouse/routes'
import { COUNTERPARTY_FORMS, COUNTERPARTY_FULLSCREEN, COUNTERPARTY_SPLIT } from '../../counterparties/routes'
import { canSeeCounterparties } from '../../counterparties/access'
import { canSeePrices } from '../../prices/access'
import { zvApi } from '../../zvyazok/api'

/**
 * Оболонка «Плану» — один продукт: задачі, заявки, склад, люди.
 * Десктоп: вузька ліва панель іконок і верхня смуга 48 px.
 * Телефон: компактна шапка й нижня панель вкладок (Хроніка · Задачі · ＋ · Постачання · Ще).
 * Коли щось відкрито на телефоні (задача, заявка, форма, файл), обидві панелі
 * ховаються — сторінка займає весь екран, «Назад» повертає до списку.
 */
const session = useSession()
const route = useRoute()
const router = useRouter()
const q = ref('')
const searchBox = ref<HTMLInputElement | null>(null)

const title = computed(() => route.meta.title ?? 'План')

/** Скільки задач з новим — бейдж на «Хроніці» (рейка й нижня вкладка). «(N) План» у вкладці — непрочитані сповіщення (NotificationsHost). */
const { counts } = useChronicleCounts()
const unread = computed(() => counts.value.tasks)
const badge = computed(() => (unread.value > 99 ? '99+' : String(unread.value)))
const onNotifications = computed(() => String(route.name).startsWith('notifications'))

const me = computed(() => session.user)
const initials = computed(() => ((me.value?.firstName ?? '').charAt(0) + (me.value?.lastName ?? '').charAt(0)).toUpperCase() || '?')
/** Посада або роль у Плані. Роль заявок («Робітник») тут не показуємо. */
const roleLabel = computed(() => me.value?.position || me.value?.workRoleLabel || '')
/** Адмін-розділ (журнал аудиту) — адміністраторам; суперадміна вводить окремий потік. */
const canAdmin = computed(() => canSeeAdmin(me.value))
/** Задачі (системний адміністратор — ні) і «Ролі й доступ» (адмін, системний адмін, суперадмін). */
const canTasks = computed(() => canSeeTasks(me.value))
const canRoles = computed(() => canManageRoles(me.value))
const canWarehouse = computed(() => canSeeWarehouse(me.value))
/** Склад на читання (продажі, бухгалтерія): «＋» там — задача, а не новий рух. */
const writesWarehouse = computed(() => canEditWarehouse(me.value))
const canCounterparties = computed(() => canSeeCounterparties(me.value))
const canPrices = computed(() => canSeePrices(me.value))
/** «Постачання» — прихований розділ без повного доступу; тоді в нижній панелі на його місці «Люди». */
const canSupply = computed(() => canSeeSupply(me.value))
/** «Звʼязок»: пункт меню й бейдж непрочитаних (опитування раз на 30 с; на самій сторінці — частіше). */
const canZv = computed(() => me.value?.zvyazok === true)
const zvUnread = ref(0)
let zvTimer: number | undefined
async function pollZv() {
    if (!canZv.value || document.hidden) return
    try {
        zvUnread.value = (await zvApi.unread()).unread
    } catch {
        /* мережа — спробуємо наступного разу */
    }
}
const onZv = computed(() => name.value === 'zvyazok')

const name = computed(() => String(route.name))
/** Сторінки-вікна (форма, файл) і відкрита праворуч картка — на телефоні на весь екран. */
const FULLSCREEN = [
    'tasks-new',
    'task-edit',
    'supply-new',
    'staff-new',
    'staff-card',
    'file',
    'task-full',
    'supply-full',
    'file-typed',
    ...WAREHOUSE_FULLSCREEN,
    ...COUNTERPARTY_FULLSCREEN,
]
const SPLIT = ['zvyazok', 'tasks-board', 'tasks-list', CHRONICLE_ROUTE, SEARCH_ROUTE, 'supply-board', 'admin-join', ...WAREHOUSE_SPLIT, ...COUNTERPARTY_SPLIT]
/** Сторінки-форми: «N» на них не відкриває ще одну форму. */
const FORM_ROUTES = ['tasks-new', 'task-edit', 'supply-new', 'staff-new', 'warehouse-item-new', 'warehouse-item-edit', 'warehouse-movement-new', ...COUNTERPARTY_FORMS]
const fullscreen = computed(() => FULLSCREEN.includes(name.value) || (SPLIT.includes(name.value) && !!route.params.id))

const onChronicle = computed(() => name.value === CHRONICLE_ROUTE || (name.value === 'tasks-board' && route.query.view === 'chronicle'))
const onSearch = computed(() => name.value === SEARCH_ROUTE || (name.value === 'tasks-board' && route.query.find === '1'))
const onTasks = computed(() => ['tasks-board', 'tasks-list', 'task-full', 'tasks-new', 'task-edit'].includes(name.value) && !onChronicle.value && !onSearch.value)
const onSupply = computed(() => name.value.startsWith('supply-'))
const onStaff = computed(() => name.value.startsWith('staff'))
const onAdmin = computed(() => name.value.startsWith('admin') && name.value !== 'admin-roles')
const onRoles = computed(() => name.value === 'admin-roles')
const onWarehouse = computed(() => name.value.startsWith('warehouse'))
const onCounterparties = computed(() => name.value.startsWith('counterpart'))
const onPrices = computed(() => name.value === 'prices')
const onMore = computed(
    () =>
        onWarehouse.value ||
        onCounterparties.value ||
        onPrices.value ||
        name.value === 'tasks-profile' ||
        onNotifications.value ||
        onAdmin.value ||
        (onStaff.value && canSupply.value),
)

/** «＋» створює те, де людина зараз: у постачанні — заявку, на складі — рух (хто веде склад), у контрагентах — контрагента, деінде — задачу. */
const newOnWarehouse = computed(() => onWarehouse.value && writesWarehouse.value)
const newTarget = computed(() =>
    onSupply.value
        ? { name: 'supply-new' }
        : newOnWarehouse.value
          ? { name: 'warehouse-movement-new' }
          : onCounterparties.value
            ? { name: 'counterparty-new' }
            : canTasks.value
              ? { name: 'tasks-new' }
              : null,
)
const newLabel = computed(() =>
    onSupply.value ? 'Заявка на постачання ( N )' : newOnWarehouse.value ? 'Новий рух ( N )' : onCounterparties.value ? 'Новий контрагент ( N )' : 'Нова задача ( N )',
)

function search() {
    router.push(searchTarget(router, q.value.trim()))
    q.value = ''
    searchBox.value?.blur()
}

/** «/» — до пошуку, «N» — нове (як у ПланФіксі), якщо курсор не в полі вводу. */
function onKey(e: KeyboardEvent) {
    if (e.ctrlKey || e.metaKey || e.altKey || typing(e.target) || route.query.f) return
    if (e.key === '/') {
        const boardFilter = document.querySelector<HTMLInputElement>('[data-board-filter], .f-search-box input')
        ;(boardFilter && boardFilter.offsetParent !== null ? boardFilter : searchBox.value)?.focus()
        e.preventDefault()
    } else if ((e.key === 'n' || e.key === 'т') && !FORM_ROUTES.includes(name.value)) {
        if (newTarget.value) router.push(newTarget.value)
        e.preventDefault()
    }
}

/** «Хто зараз у Плані»: heartbeat з розділом (лише назва розділу, без id) — один на вкладку. */
const presence = usePresence()
const section = computed(() => presenceSection(name.value, route.query))
watch(section, (now) => presence.setSection(now))
// Зі сторінки «Звʼязку» вийшли — бейдж одразу свіжий.
watch(onZv, () => void pollZv())

onMounted(() => {
    window.addEventListener('keydown', onKey)
    presence.start(section.value)
    void pollZv()
    zvTimer = window.setInterval(() => void pollZv(), 30_000)
})
onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKey)
    presence.stop()
    window.clearInterval(zvTimer)
})
</script>

<template>
    <div class="p-shell" :class="{ 'task-open': fullscreen }">
        <nav class="p-rail" aria-label="Розділи">
            <router-link :to="canTasks ? { name: 'tasks' } : { name: 'admin-roles' }" class="p-logo" title="План">П</router-link>
            <router-link v-if="canTasks" :to="{ name: 'tasks' }" class="p-rail-btn" :class="{ on: name === 'tasks' }" title="Огляд">
                <Icon name="home" />
                <span>Огляд</span>
            </router-link>
            <router-link :to="chronicleTarget(router)" class="p-rail-btn" :class="{ on: onChronicle }" title="Хроніка">
                <Icon name="activity" />
                <span>Хроніка</span>
                <b v-if="unread" class="p-badge" :aria-label="unread + ' задач з новим'">{{ badge }}</b>
            </router-link>
            <router-link v-if="canTasks" :to="{ name: 'tasks-board' }" class="p-rail-btn" :class="{ on: onTasks }" title="Задачі">
                <Icon name="board" />
                <span>Задачі</span>
            </router-link>
            <router-link v-if="canZv" :to="{ name: 'zvyazok' }" class="p-rail-btn" :class="{ on: onZv }" title="Звʼязок" data-testid="rail-zvyazok">
                <Icon name="chat" />
                <span>Звʼязок</span>
                <b v-if="zvUnread" class="p-badge" :aria-label="zvUnread + ' непрочитаних'">{{ zvUnread > 99 ? '99+' : zvUnread }}</b>
            </router-link>
            <router-link v-if="canSupply" :to="{ name: 'supply-board' }" class="p-rail-btn" :class="{ on: onSupply }" title="Постачання">
                <Icon name="clipboard" />
                <span>Постачання</span>
            </router-link>
            <router-link v-if="canWarehouse" :to="{ name: 'warehouse' }" class="p-rail-btn" :class="{ on: onWarehouse }" title="Склад">
                <Icon name="warehouse" />
                <span>Склад</span>
            </router-link>
            <router-link
                v-if="canCounterparties"
                :to="{ name: 'counterparties' }"
                class="p-rail-btn"
                :class="{ on: onCounterparties }"
                title="Контрагенти"
                data-testid="rail-counterparties"
            >
                <Icon name="building" />
                <span>Контраг.</span>
            </router-link>
            <router-link v-if="canPrices" :to="{ name: 'prices' }" class="p-rail-btn" :class="{ on: onPrices }" title="Ціни конкурентів" data-testid="rail-prices">
                <Icon name="tag" />
                <span>Ціни</span>
            </router-link>
            <router-link v-if="me?.fleet" :to="{ name: 'schedule' }" class="p-rail-btn" title="Автопарк">
                <Icon name="truck" />
                <span>Авто</span>
            </router-link>
            <router-link :to="searchTarget(router)" class="p-rail-btn" :class="{ on: onSearch }" title="Пошук ( / )">
                <Icon name="search" />
                <span>Пошук</span>
            </router-link>
            <router-link :to="{ name: 'notifications' }" class="p-rail-btn" :class="{ on: onNotifications }" title="Сповіщення" data-testid="rail-bell">
                <NotificationBell label />
            </router-link>
            <router-link :to="{ name: 'staff' }" class="p-rail-btn" :class="{ on: onStaff }" title="Співробітники">
                <Icon name="users" />
                <span>Люди</span>
            </router-link>
            <router-link v-if="canRoles" :to="{ name: 'admin-roles' }" class="p-rail-btn" :class="{ on: onRoles }" title="Ролі й доступ" data-testid="rail-roles">
                <Icon name="users" />
                <span>Ролі</span>
            </router-link>
            <router-link v-if="canAdmin" :to="{ name: 'admin' }" class="p-rail-btn" :class="{ on: onAdmin }" title="Адмін">
                <Icon name="shield" />
                <span>Адмін</span>
            </router-link>
            <span class="p-rail-sp" />
            <router-link v-if="newTarget" :to="newTarget" class="p-rail-btn p-rail-new" :title="newLabel" :aria-label="newLabel"><Icon name="plus" :stroke="2.2" /></router-link>
            <router-link :to="{ name: 'tasks-profile' }" class="p-rail-btn" :class="{ on: name === 'tasks-profile' }" title="Профіль">
                <Icon name="user" />
                <span>Профіль</span>
            </router-link>
        </nav>

        <div class="p-main">
            <header class="p-top">
                <h1 class="p-top-title">{{ title }}</h1>
                <form class="p-top-search" role="search" @submit.prevent="search">
                    <Icon name="search" :size="16" />
                    <input ref="searchBox" v-model="q" type="search" placeholder="Пошук по всьому" aria-label="Пошук по всьому: задачі, заявки, склад, файли, люди" />
                    <kbd>/</kbd>
                </form>
                <PresenceIndicator />
                <router-link :to="{ name: 'tasks-profile' }" class="p-me" title="Профіль">
                    <span class="p-me-ava">{{ initials }}</span>
                    <span class="p-me-text">
                        <b>{{ me?.name }}</b>
                        <small>{{ roleLabel }}</small>
                    </span>
                </router-link>
            </header>

            <header class="p-mtop">
                <template v-if="name === 'tasks' || name === 'tasks-board'">
                    <div class="p-seg" role="tablist">
                        <router-link :to="{ name: 'tasks' }" :class="{ on: name === 'tasks' }">Огляд</router-link>
                        <router-link :to="{ name: 'tasks-board' }" :class="{ on: name === 'tasks-board' && !onChronicle && !onSearch }">Дошка</router-link>
                    </div>
                </template>
                <h1 v-else class="p-top-title">{{ title }}</h1>
                <PresenceIndicator compact />
                <router-link :to="searchTarget(router)" class="p-icon-btn p-mtop-search" title="Пошук" aria-label="Пошук"><Icon name="search" /></router-link>
                <router-link
                    :to="{ name: 'notifications' }"
                    class="p-icon-btn p-mtop-2 p-mtop-bell"
                    :class="{ on: onNotifications }"
                    title="Сповіщення"
                    aria-label="Сповіщення"
                    data-testid="mobile-bell"
                >
                    <NotificationBell />
                </router-link>
            </header>

            <main class="p-content">
                <slot />
            </main>
        </div>

        <nav class="p-tabbar" aria-label="Вкладки">
            <router-link :to="chronicleTarget(router)" :class="{ on: onChronicle }">
                <Icon name="activity" />
                <span>Хроніка</span>
                <b v-if="unread" class="p-badge" :aria-label="unread + ' задач з новим'">{{ badge }}</b>
            </router-link>
            <router-link v-if="canTasks" :to="{ name: 'tasks-board' }" :class="{ on: onTasks }">
                <Icon name="board" />
                <span>Задачі</span>
            </router-link>
            <router-link v-else-if="canRoles" :to="{ name: 'admin-roles' }" :class="{ on: onRoles }" data-testid="tab-roles">
                <Icon name="shield" />
                <span>Ролі</span>
            </router-link>
            <router-link v-if="newTarget" :to="newTarget" class="p-tab-new" :aria-label="newLabel"><Icon name="plus" :size="26" :stroke="2.2" /></router-link>
            <router-link v-if="canSupply" :to="{ name: 'supply-board' }" :class="{ on: onSupply }">
                <Icon name="clipboard" />
                <span>Постачання</span>
            </router-link>
            <router-link v-else :to="{ name: 'staff' }" :class="{ on: onStaff }" data-testid="tab-staff">
                <Icon name="users" />
                <span>Люди</span>
            </router-link>
            <router-link :to="{ name: 'tasks-profile' }" :class="{ on: onMore }">
                <Icon name="menu" />
                <span>Ще</span>
            </router-link>
        </nav>

        <NotificationsHost />
        <NewsPopup />
    </div>
</template>
