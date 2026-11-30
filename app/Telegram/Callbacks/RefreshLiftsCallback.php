<?php

declare(strict_types=1);

namespace App\Telegram\Callbacks;

use App\Telegram\Commands\LiftsCommand;
use Exception;
use Illuminate\Support\Facades\Log;
use Telegram\Bot\Api;
use Telegram\Bot\Objects\CallbackQuery;

class RefreshLiftsCallback
{
    protected Api $telegram;

    public function __construct(Api $telegram)
    {
        $this->telegram = $telegram;
    }
    
    public function handle(CallbackQuery $callbackQuery): void
    {
        // Сначала сразу отвечаем на callback (это нужно сделать быстро)
        try {
            $this->telegram->answerCallbackQuery([
                'callback_query_id' => $callbackQuery->id,
                'text' => '🔄 Обновляем...',
                'show_alert' => false
            ]);
        } catch (\Exception $e) {
            // Игнорируем ошибки answerCallbackQuery (callback может быть устаревшим)
            Log::warning('Failed to answer callback query: ' . $e->getMessage());
        }

        // Получаем обновленные данные
        $text = LiftsCommand::statusText();

        // old posts still have the refresh button: this swaps it for the bot link
        $keyboard = LiftsCommand::channelKeyboard();


	    try {
            // Обновляем сообщение
            $this->telegram->editMessageText([
                'chat_id' => $callbackQuery->message->chat->id,
                'message_id' => $callbackQuery->message->messageId,
                'text' => $text,
                'parse_mode' => 'Markdown',
                'reply_markup' => $keyboard
            ]);
        } catch (Exception $e) {
            // Если сообщение не изменилось или другая ошибка
            Log::warning('Failed to edit message: ' . $e->getMessage());
            // Можно попробовать отправить новое сообщение в чат
            // (но только если это не канал, иначе будет спам)
        }
    }
}