/**
 * Масштаб у переглядачі файлів (Олександр 23.11: креслення з дрібним шрифтом).
 * 1 = «вмістити» (як було), кнопки −/+ ходять по сходинках, коліщатко й щипок — плавно.
 */
export const ZOOM_MIN = 0.5
export const ZOOM_MAX = 8
const STEPS = [0.5, 0.75, 1, 1.25, 1.5, 2, 3, 4, 6, 8]

export function clampZoom(z: number): number {
    return Math.min(ZOOM_MAX, Math.max(ZOOM_MIN, z))
}

/** Наступна сходинка вгору/вниз від поточного (будь-якого, і проміжного після щипка) масштабу. */
export function stepZoom(z: number, dir: 1 | -1): number {
    if (dir > 0) return STEPS.find((s) => s > z + 0.001) ?? ZOOM_MAX
    return [...STEPS].reverse().find((s) => s < z - 0.001) ?? ZOOM_MIN
}

/** Множник масштабу за подією коліщатка: миша (рядки) і тачпад (пікселі, щипок = ctrl+wheel). */
export function wheelFactor(e: Pick<WheelEvent, 'deltaY' | 'deltaMode'>): number {
    const px = e.deltaMode === 1 ? e.deltaY * 16 : e.deltaMode === 2 ? e.deltaY * 400 : e.deltaY
    return Math.exp(-Math.max(-300, Math.min(300, px)) * 0.002)
}

export function zoomLabel(z: number): string {
    return Math.round(z * 100) + '%'
}
