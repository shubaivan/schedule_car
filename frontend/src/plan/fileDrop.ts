import { ref, type Ref } from 'vue'

/** Тягнуть саме файли з компʼютера (а не текст чи посилання зі сторінки). */
export function hasFiles(e: DragEvent): boolean {
    return !!e.dataTransfer && Array.from(e.dataTransfer.types).includes('Files')
}

export interface FileDrop {
    dragging: Ref<boolean>
    onDragEnter: (e: DragEvent) => void
    onDragOver: (e: DragEvent) => void
    onDragLeave: (e: DragEvent) => void
    onDrop: (e: DragEvent) => void
}

/**
 * Зона, куди можна перетягнути файли: підсвітка, поки файл над зоною, і передача файлів у `accept`.
 * `enabled()` = false — зона мовчить, і файл ловить глобальний запобіжник (браузер його не відкриє).
 */
export function useFileDrop(accept: (files: File[]) => void, enabled: () => boolean = () => true): FileDrop {
    const dragging = ref(false)
    let depth = 0
    const ours = (e: DragEvent) => hasFiles(e) && enabled()
    return {
        dragging,
        onDragEnter(e) {
            if (!ours(e)) return
            e.preventDefault()
            depth++
            dragging.value = true
        },
        onDragOver(e) {
            if (!ours(e)) return
            e.preventDefault()
            if (e.dataTransfer) e.dataTransfer.dropEffect = 'copy'
        },
        onDragLeave(e) {
            if (!hasFiles(e)) return
            depth = Math.max(0, depth - 1)
            if (!depth) dragging.value = false
        },
        onDrop(e) {
            const files = Array.from(e.dataTransfer?.files ?? [])
            const take = ours(e)
            depth = 0
            dragging.value = false
            if (!take) return
            e.preventDefault()
            if (files.length) accept(files)
        },
    }
}

/**
 * Файл, кинутий повз зону, браузер відкриває замість «Плану» — і недописане пропадає.
 * Тут такі кидки гасимо: курсор показує «не можна», сторінка лишається.
 */
export function installFileDropGuard(): void {
    const guard = (e: DragEvent) => {
        if (e.defaultPrevented || !hasFiles(e)) return
        // Видиме поле вибору файлу (<input type="file">) приймає кинутий файл саме — йому не заважаємо.
        if ((e.target as HTMLElement | null)?.closest?.('input[type=file]')) return
        e.preventDefault()
        if (e.dataTransfer) e.dataTransfer.dropEffect = 'none'
    }
    window.addEventListener('dragover', guard)
    window.addEventListener('drop', guard)
}
