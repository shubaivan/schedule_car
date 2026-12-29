import type { ApiUser } from '../../app/api'

/** Пункт «Ціни» (рейка, «Ще») — лише директор і економіст (право prices.view; інакше API відповідає 403). */
export function canSeePrices(user: ApiUser | null | undefined): boolean {
    return user?.capabilities?.['prices.view'] === true
}
