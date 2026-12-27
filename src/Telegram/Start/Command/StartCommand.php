<?php

namespace App\Telegram\Start\Command;

use App\Service\ChatScreen;
use App\Service\FleetSection;
use App\Service\TelegramUserService;
use App\Supply\Telegram\SupplyCallback;
use App\Warehouse\Service\WarehouseSection;
use App\Warehouse\Telegram\WarehouseCallback;
use Override;
use SergiX44\Nutgram\Handlers\Type\Command\Command;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Головне меню: два розділи — постачання і автопарк.
 * Один бот на обидва напрямки, щоб працівник тримав один контакт і одну реєстрацію.
 */
class StartCommand implements Command
{
    public const MAIN_MENU = 'main-menu';
    public const FLEET_MENU = 'fleet-menu';

    #[Override]
    public function description(): string
    {
        return 'Початок спілкування';
    }

    /**
     * ChatScreen і решта приходять параметрами: Nutgram бере їх із контейнера під час виклику.
     */
    public function __invoke(
        Nutgram $bot,
        ChatScreen $screen,
        FleetSection $fleet,
        WarehouseSection $warehouse,
        TelegramUserService $users,
    ): void {
        $screen->render($bot, 'Вітаю! Оберіть розділ:', self::mainMenuKeyboard(
            $fleet->isEnabled(),
            $warehouse->inMenuFor($users->getCurrentUser()),
        ));
    }

    /**
     * Вимкнений автопарк не просто нікуди не веде — його кнопки тут немає взагалі.
     * Склад бачать лише ті, хто його веде: решта потрапляє туди сканом наклейки.
     */
    public static function mainMenuKeyboard(bool $withFleet = true, bool $withWarehouse = false): InlineKeyboardMarkup
    {
        $markup = new InlineKeyboardMarkup();
        $row = [new InlineKeyboardButton('📦 Постачання', callback_data: SupplyCallback::MENU)];

        if ($withFleet) {
            $row[] = new InlineKeyboardButton('🚗 Автопарк', callback_data: self::FLEET_MENU);
        }

        $markup->addRow(...$row);

        if ($withWarehouse) {
            $markup->addRow(new InlineKeyboardButton('🏗 Склад', callback_data: WarehouseCallback::MENU));
        }

        return $markup;
    }

    public static function homeButton(): InlineKeyboardButton
    {
        return new InlineKeyboardButton('🏠 На головну', callback_data: self::MAIN_MENU);
    }

    /**
     * Останній ряд будь-якого екрана: крок назад і вихід на головну.
     *
     * Тримаємо його однаковим і завжди на одному місці — людина не має шукати
     * вихід очима, а екранів без виходу не буває взагалі.
     *
     * @return InlineKeyboardButton[]
     */
    public static function navRow(string $backCallback, string $backLabel = '⬅️ Назад'): array
    {
        return [
            new InlineKeyboardButton($backLabel, callback_data: $backCallback),
            self::homeButton(),
        ];
    }
}
