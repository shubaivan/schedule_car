<?php

namespace App\Tasks\Service;

use App\Tasks\Entity\TaskAttachment;
use App\Tasks\Message\RenderPdfPages;
use GdImage;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Превʼю вкладень — головна фішка чату задач.
 *
 * - Картинка: мініатюра 640px і копія до 1920px для лайтбокса (GD, з EXIF-поворотом).
 * - PDF: кількість сторінок (pdfinfo) і перша сторінка мініатюрою (pdftoppm);
 *   решту сторінок домальовує фоновий воркер (RenderPdfPages) одразу після завантаження
 *   або при першому перегляді. Запит сайту малює сам лише коли є вільне «місце»
 *   (не більше WEB_SLOTS одночасно) і коротко (WEB_TIMEOUT); інакше — «ще готується»,
 *   переглядач спробує за мить. Великий альбом не займає всі процеси php-fpm (26.11).
 * - Офісні (docx/xlsx/…): LibreOffice headless → PDF → далі як PDF. Це важко,
 *   тож лише по одному за раз (flock) і з таймаутом: сервер важливіший за превʼю.
 */
class PreviewGenerator
{
    private const int THUMB = 640;
    private const int VIEW = 1920;
    private const int PAGE = 1600;
    /** Сторінка «для читання дрібного» (креслення A1–A0): лише на вимогу при збільшенні. */
    private const int PAGE_HD = 4096;
    /** Скільки сторінок водночас можуть малювати запити сайту (php-fpm plan: 4 процеси). */
    private const int WEB_SLOTS = 2;
    private const int WEB_TIMEOUT = 15;
    private const int BACKGROUND_TIMEOUT = 60;
    /** Фонова порція: стільки секунд малюємо, далі — нове повідомлення в чергу (події «Плану» не чекають). */
    private const int BATCH_SECONDS = 20;
    private const int MAX_PAGES = 500;
    /** Повторно ставити файл у чергу не частіше (поки попередня порція ще в роботі). */
    private const int QUEUED_TTL = 300;

    /** Після перетворення ставити сторінки у фон (вимикає лише refitSheet: тисячі старих файлів — на вимогу). */
    private bool $queuePages = true;

    public function __construct(
        private AttachmentStorage $storage,
        private LoggerInterface $logger,
        private MessageBusInterface $bus,
    ) {
    }

    /** Чи важка генерація (офіс) — таку відкладаємо на після відповіді. */
    public static function isHeavy(TaskAttachment $attachment): bool
    {
        return $attachment->getKind() === TaskAttachment::KIND_OFFICE;
    }

    /**
     * @return bool false — не взялися (зайнятий конвертер); стан лишається pending
     */
    public function generate(TaskAttachment $attachment): bool
    {
        try {
            return match ($attachment->getKind()) {
                TaskAttachment::KIND_IMAGE => $this->image($attachment),
                TaskAttachment::KIND_PDF => $this->pdf($attachment, $this->storage->original($attachment)),
                TaskAttachment::KIND_OFFICE => $this->office($attachment),
                default => true,
            };
        } catch (Throwable $e) {
            $this->logger->warning('Task preview failed', [
                'attachment' => $attachment->getId(),
                'kind' => $attachment->getKind(),
                'error' => $e->getMessage(),
            ]);
            $attachment->previewFailed();

            return true;
        }
    }

    /**
     * Сторінка PDF у JPEG для запиту сайту; малюємо один раз і кешуємо. $hd — велика (PAGE_HD),
     * її переглядач просить лише при збільшенні, щоб на кресленнях читався дрібний шрифт.
     *
     * @return string|false|null шлях до JPEG; false — ще готується (спробувати за мить); null — такої сторінки немає
     */
    public function page(TaskAttachment $attachment, int $page, bool $hd = false): string|false|null
    {
        if (! $attachment->isPaged() || $page < 1 || $page > (int) $attachment->getPages()) {
            return null;
        }

        $target = $this->storage->page($attachment, $page, $hd);

        if (is_file($target)) {
            return $target;
        }

        $normal = $this->storage->page($attachment, $page);

        // Велика — лише у фоні (довга й важка); поки її немає — звичайна, якщо вже є.
        if ($hd) {
            if (! $this->failed($target)) {
                $this->queue($attachment, $page);
            }

            return is_file($normal) ? $normal : $this->page($attachment, $page);
        }

        // Ця сторінка не малюється взагалі (битий PDF) — не мучимо ні сайт, ні фон.
        if ($this->failed($target)) {
            return null;
        }

        $this->queue($attachment);

        // Запит малює сам лише з вільним місцем і коротко; сторінку, що вже не вклалась у час
        // сайту, лишаємо фону (позначка .slow), щоб повтори переглядача не палили процеси.
        $slow = $target . '.slow';

        if (is_file($slow) && time() - (int) filemtime($slow) < self::QUEUED_TTL) {
            return false;
        }

        $slot = $this->webSlot();

        if ($slot !== null) {
            try {
                if (! is_file($target)) {
                    $broken = $this->renderPdfPage($this->storage->pdf($attachment), $page, self::PAGE, $target, self::WEB_TIMEOUT, trim: $this->trims($attachment));

                    if (! is_file($target) && ! $broken) {
                        @touch($slow);
                    }
                }
            } finally {
                @flock($slot, LOCK_UN);
                fclose($slot);
            }
        }

        return is_file($target) ? $target : false;
    }

    /**
     * Фон: звичайні сторінки від $from, порціями по BATCH_SECONDS; що не встигли — наступним
     * повідомленням із того місця (а не з початку). Сторінка, що не вдалась і у фоні, отримує
     * позначку .failed і більше не пробується — ланцюжок не крутиться на ній по колу.
     */
    public function renderPagesInBackground(TaskAttachment $attachment, int $from = 1): void
    {
        $pdf = $this->storage->pdf($attachment);
        $pages = min((int) $attachment->getPages(), self::MAX_PAGES);
        $started = microtime(true);

        for ($n = max(1, $from); $n <= $pages; ++$n) {
            $target = $this->storage->page($attachment, $n);

            if (is_file($target) || $this->failed($target)) {
                continue;
            }

            if (microtime(true) - $started > self::BATCH_SECONDS) {
                $this->bus->dispatch(new RenderPdfPages((int) $attachment->getId(), null, $n));
                $this->markQueued($attachment, null);

                return;
            }

            // .failed — лише коли PDF справді не малюється; таймаут чи зупинка воркера — ні.
            if ($this->renderPdfPage($pdf, $n, self::PAGE, $target, self::BACKGROUND_TIMEOUT, background: true, trim: $this->trims($attachment))) {
                @touch($target . '.failed');
            }
        }

        @unlink($this->queuedMarker($attachment, null));
    }

    public function renderHdInBackground(TaskAttachment $attachment, int $page): void
    {
        if ($page >= 1 && $page <= (int) $attachment->getPages()) {
            $target = $this->storage->page($attachment, $page, true);

            if (! is_file($target) && ! $this->failed($target)) {
                if ($this->renderPdfPage($this->storage->pdf($attachment), $page, self::PAGE_HD, $target, self::BACKGROUND_TIMEOUT, background: true, trim: $this->trims($attachment))) {
                    @touch($target . '.failed');
                }
            }
        }

        @unlink($this->queuedMarker($attachment, $page));
    }

    /** Сторінка не вдалась у фоні: добу не пробуємо знову (потім — ще раз, раптом був збій сервера). */
    private function failed(string $target): bool
    {
        $marker = $target . '.failed';

        return is_file($marker) && time() - (int) filemtime($marker) < 86400;
    }

    /**
     * Перегенерувати превʼю вже завантаженої Excel-таблиці «по ширині» (SheetFit) — для файлів,
     * перетворених раніше. Сторінки старого PDF видаляються; нові малюються при першому перегляді.
     *
     * @return bool false — конвертер зайнятий, спробувати пізніше
     */
    public function refitSheet(TaskAttachment $attachment): bool
    {
        if (! $this->trims($attachment)) {
            return true;
        }

        // Не вийде — лишаємо старе превʼю як було (старий doc.pdf замінюється лише вдалим).
        $state = [$attachment->getPreviewState(), $attachment->getPages(), $attachment->getWidth(), $attachment->getHeight()];
        $pdf = $this->storage->pdf($attachment);
        $backup = $pdf . '.bak';
        $hadPdf = is_file($pdf) && copy($pdf, $backup);
        $this->queuePages = false;

        try {
            $done = $this->office($attachment);
        } catch (Throwable $e) {
            $this->logger->warning('Sheet refit failed', ['attachment' => $attachment->getId(), 'error' => $e->getMessage()]);
            $done = true;
        } finally {
            $this->queuePages = true;
        }

        if (! $done) {
            return false;
        }

        if ($attachment->getPreviewState() !== TaskAttachment::PREVIEW_READY && $state[0] === TaskAttachment::PREVIEW_READY) {
            // Разом зі станом — і старий PDF, якщо новий уже встиг його замінити.
            if ($hadPdf) {
                rename($backup, $pdf);
            }
            $attachment->previewReady($state[1], $state[2], $state[3]);
        }

        if (is_file($backup)) {
            @unlink($backup);
        }

        // Сторінки старого PDF — геть; нові намалюються при першому перегляді.
        $this->dropPages($attachment);

        return true;
    }

    private function dropPages(TaskAttachment $attachment): void
    {
        $dir = $this->storage->previewDir($attachment);

        foreach ([...glob($dir . '/page-*') ?: [], ...glob($dir . '/.queued*') ?: []] as $file) {
            @unlink($file);
        }
    }

    /** Поставити файл (або одну велику сторінку) у фонову чергу, якщо його там ще немає. */
    public function queue(TaskAttachment $attachment, ?int $hdPage = null): void
    {
        $marker = $this->queuedMarker($attachment, $hdPage);

        if (is_file($marker) && time() - (int) filemtime($marker) < self::QUEUED_TTL) {
            return;
        }

        try {
            $this->bus->dispatch(new RenderPdfPages((int) $attachment->getId(), $hdPage));
            $this->markQueued($attachment, $hdPage);
        } catch (Throwable $e) {
            $this->logger->warning('Page render not queued', ['attachment' => $attachment->getId(), 'error' => $e->getMessage()]);
        }
    }

    private function queuedMarker(TaskAttachment $attachment, ?int $hdPage): string
    {
        return $this->storage->previewDir($attachment) . '/.queued' . ($hdPage !== null ? '-hd-' . $hdPage : '');
    }

    private function markQueued(TaskAttachment $attachment, ?int $hdPage): void
    {
        @touch($this->queuedMarker($attachment, $hdPage));
    }

    /**
     * @return resource|null вільне місце для малювання в запиті сайту (тримати до кінця, потім flock UN);
     *                       null — обидва зайняті
     */
    private function webSlot()
    {
        for ($i = 0; $i < self::WEB_SLOTS; ++$i) {
            $path = $this->storage->root() . '/.page-slot-' . $i . '.lock';
            $fresh = ! is_file($path);
            $lock = @fopen($path, 'c');

            if ($lock === false) {
                // Файл замка не відкрився (права після ручного запуску від іншого користувача) — не
                // ламаємо перегляд: малюємо як раніше, але пишемо в лог, щоб це полагодили.
                $this->logger->warning('Page render slot not available', ['path' => $path]);

                return @fopen('php://memory', 'r') ?: null;
            }

            if ($fresh) {
                @chmod($path, 0o666);
            }

            if (flock($lock, LOCK_EX | LOCK_NB)) {
                return $lock;
            }

            fclose($lock);
        }

        return null;
    }

    public static function available(): array
    {
        $finder = new ExecutableFinder();

        return [
            'pdftoppm' => $finder->find('pdftoppm') !== null,
            'libreoffice' => $finder->find('soffice') !== null || $finder->find('libreoffice') !== null,
        ];
    }

    private function image(TaskAttachment $attachment): bool
    {
        $source = $this->storage->original($attachment);
        $image = $this->load($source, $attachment->getMime());

        if ($image === null) {
            $attachment->previewFailed();

            return true;
        }

        $width = imagesx($image);
        $height = imagesy($image);

        $this->saveScaled($image, self::THUMB, $this->storage->thumb($attachment), 80);
        $this->saveScaled($image, self::VIEW, $this->storage->view($attachment), 85);
        unset($image);

        $attachment->previewReady(null, $width, $height);

        return true;
    }

    private function pdf(TaskAttachment $attachment, string $pdf): bool
    {
        $info = new Process(['pdfinfo', $pdf]);
        $info->setTimeout(20)->run();
        $pages = preg_match('/^Pages:\s+(\d+)/m', $info->getOutput(), $m) ? (int) $m[1] : 0;

        if (! $info->isSuccessful() || $pages < 1) {
            $attachment->previewFailed();

            return true;
        }

        $thumb = $this->storage->thumb($attachment);
        $this->renderPdfPage($pdf, 1, self::THUMB, $thumb, 30, trim: $this->trims($attachment));

        if (! is_file($thumb)) {
            $attachment->previewFailed();

            return true;
        }

        [$width, $height] = getimagesize($thumb) ?: [null, null];
        $attachment->previewReady($pages, $width, $height);

        // Решту сторінок — одразу у фон: коли людина відкриє перегляд, вони вже будуть готові.
        if ($attachment->getId() !== null && $this->queuePages) {
            $this->queue($attachment);
        }

        return true;
    }

    private function office(TaskAttachment $attachment): bool
    {
        $dir = $this->storage->previewDir($attachment);
        $lock = fopen($this->storage->root() . '/.office.lock', 'c');

        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            return false;
        }

        try {
            $finder = new ExecutableFinder();
            $binary = $finder->find('soffice') ?? $finder->find('libreoffice');

            if ($binary === null) {
                $attachment->previewFailed();

                return true;
            }

            // Свій профіль LibreOffice у var/: у www-data немає домашньої теки,
            // а спільний профіль двох процесів LibreOffice ламає.
            $profile = $this->storage->root() . '/.lo-profile';
            $work = $dir . '/convert';
            $this->clean($work);
            @mkdir($work, 0775, true);

            // Excel: копія з «вмістити по ширині», щоб широка таблиця не різалась на сторінки (SheetFit).
            $source = $this->storage->original($attachment);
            $name = $attachment->getOriginalName();

            if (SheetFit::isSheet($name)) {
                $xlsx = $source;

                if (SheetFit::needsXlsx($name)) {
                    // Не вийшло (таймаут, «xls», що насправді HTML) — перетворюємо оригінал, як раніше.
                    try {
                        $this->libreOffice($binary, $profile, 'xlsx', $work . '/xlsx', $source);
                    } catch (Throwable $e) {
                        $this->logger->info('xls to xlsx failed', ['attachment' => $attachment->getId(), 'error' => $e->getMessage()]);
                    }
                    $xlsx = (glob($work . '/xlsx/*.xlsx') ?: [null])[0];
                }

                if ($xlsx !== null) {
                    $source = SheetFit::fit($xlsx, $work . '/sheet.xlsx') ? $work . '/sheet.xlsx' : $xlsx;
                }
            }

            $process = $this->libreOffice($binary, $profile, 'pdf', $work, $source);

            $produced = glob($work . '/*.pdf') ?: [];

            if ($produced === []) {
                $this->logger->warning('LibreOffice produced nothing', [
                    'attachment' => $attachment->getId(),
                    'error' => mb_substr($process->getErrorOutput(), 0, 500),
                ]);
                $this->clean($work);
                $attachment->previewFailed();

                return true;
            }

            rename($produced[0], $this->storage->pdf($attachment));
            $this->clean($work);

            return $this->pdf($attachment, $this->storage->pdf($attachment));
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function libreOffice(string $binary, string $profile, string $format, string $outDir, string $file): Process
    {
        $process = new Process([
            'nice', '-n', '10', $binary,
            '-env:UserInstallation=file://' . $profile,
            '--headless', '--norestore', '--nologo', '--nofirststartwizard',
            '--convert-to', $format, '--outdir', $outDir,
            $file,
        ], null, ['HOME' => $profile]);
        $process->setTimeout(90)->run();

        return $process;
    }

    /** Тимчасова тека перетворення — порожня перед і після (лишки попереднього збою не підхопимо). */
    private function clean(string $dir): void
    {
        foreach (['/xlsx/*', '/xlsx/.~lock*', '/*', '/.~lock*'] as $pattern) {
            foreach (glob($dir . $pattern) ?: [] as $file) {
                is_dir($file) ? @rmdir($file) : @unlink($file);
            }
        }
        @rmdir($dir);
    }

    /** Таблиці Excel: біле поле навколо таблиці обрізаємо (сторінка A4 майже порожня, таблиця — дрібна). */
    private function trims(TaskAttachment $attachment): bool
    {
        return $attachment->getKind() === TaskAttachment::KIND_OFFICE && SheetFit::isSheet($attachment->getOriginalName());
    }

    /**
     * @return bool true — сторінку не намалювати в принципі (pdftoppm сам відповів помилкою: битий PDF);
     *              false — намальовано або перервано ззовні (таймаут, сигнал при зупинці воркера, OOM) — спробувати пізніше
     */
    private function renderPdfPage(string $pdf, int $page, int $size, string $target, int $timeout = self::BACKGROUND_TIMEOUT, bool $background = false, bool $trim = false): bool
    {
        // Малюємо в тимчасовий файл і переносимо лише вдалий результат: два одночасні запити
        // тієї самої сторінки не віддадуть недописаний JPEG, а збій чи таймаут не лишить у кеші
        // битого файлу (наступний запит спробує ще раз).
        $base = substr($target, 0, -4) . '.tmp-' . bin2hex(random_bytes(4));
        $tmp = $base . '.jpg';
        $command = [
            'pdftoppm', '-f', (string) $page, '-l', (string) $page,
            '-scale-to', (string) $size, '-jpeg', '-jpegopt', 'quality=82',
            '-singlefile', $pdf, $base,
        ];
        // Фон поступається сайту процесором.
        $process = new Process($background ? ['nice', '-n', '10', ...$command] : $command);

        $broken = false;

        try {
            $process->setTimeout($timeout)->run();
            $ok = $process->isSuccessful() && is_file($tmp) && filesize($tmp) > 0 && getimagesize($tmp) !== false;
            // Справжня помилка pdftoppm — код виходу > 0 без сигналу; nice передає код як є.
            $broken = ! $ok && ! $process->hasBeenSignaled() && (int) $process->getExitCode() > 0;
        } catch (Throwable $e) {
            $this->logger->warning('pdftoppm failed', ['page' => $page, 'size' => $size, 'error' => $e->getMessage()]);
            $ok = false;
        }

        if ($ok) {
            if ($trim) {
                $this->trim($tmp);
            }
            rename($tmp, $target);

            return false;
        }

        if (is_file($tmp)) {
            unlink($tmp);
        }

        return $broken;
    }

    /** Обрізати біле поле навколо вмісту (з невеликим відступом); не вийшло — лишаємо як є. */
    private function trim(string $jpeg): void
    {
        $image = @imagecreatefromjpeg($jpeg);

        if (! $image instanceof GdImage) {
            return;
        }

        $white = imagecolorallocate($image, 255, 255, 255);
        // Поріг 0.1: JPEG дає майже-білий шум біля ліній, його вважаємо полем.
        $cropped = @imagecropauto($image, IMG_CROP_THRESHOLD, 0.1, (int) $white);
        unset($image);

        if (! $cropped instanceof GdImage) {
            return;
        }

        $width = imagesx($cropped);
        $height = imagesy($cropped);
        $margin = max(12, (int) round(max($width, $height) * 0.02));
        $out = imagecreatetruecolor($width + 2 * $margin, $height + 2 * $margin);
        imagefill($out, 0, 0, (int) imagecolorallocate($out, 255, 255, 255));
        imagecopy($out, $cropped, $margin, $margin, 0, 0, $width, $height);
        imagejpeg($out, $jpeg, 82);
    }

    private function load(string $path, string $mime): ?GdImage
    {
        $image = match (true) {
            str_contains($mime, 'jpeg') || str_contains($mime, 'jpg') => @imagecreatefromjpeg($path),
            str_contains($mime, 'png') => @imagecreatefrompng($path),
            str_contains($mime, 'gif') => @imagecreatefromgif($path),
            str_contains($mime, 'webp') => @imagecreatefromwebp($path),
            default => @imagecreatefromstring((string) file_get_contents($path)),
        };

        if (! $image instanceof GdImage) {
            return null;
        }

        // Фото з телефона лежать «боком» з EXIF-орієнтацією — повертаємо, як бачить людина.
        if (str_contains($mime, 'jpeg') && function_exists('exif_read_data')) {
            $orientation = (int) (@exif_read_data($path)['Orientation'] ?? 1);
            $angle = match ($orientation) {
                3 => 180,
                6 => -90,
                8 => 90,
                default => 0,
            };

            if ($angle !== 0) {
                $rotated = imagerotate($image, $angle, 0);

                if ($rotated instanceof GdImage) {
                    $image = $rotated;
                }
            }
        }

        return $image;
    }

    private function saveScaled(GdImage $image, int $max, string $target, int $quality): void
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, $max / max($width, $height));
        $w = max(1, (int) round($width * $scale));
        $h = max(1, (int) round($height * $scale));

        $canvas = imagecreatetruecolor($w, $h);
        // Прозорий PNG на білому — JPEG прозорості не має.
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $w, $h, $width, $height);
        imageinterlace($canvas, true);
        imagejpeg($canvas, $target, $quality);
    }
}
