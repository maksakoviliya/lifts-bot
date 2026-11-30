<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Telegram\Commands\LiftsCommand;
use Exception;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Telegram\Bot\Laravel\Facades\Telegram;

/**
 * Posts the lifts status to the channel once a day; with --edit keeps that post up to date
 * (site data, votes, weather), touching Telegram only when the text actually changed.
 */
class SendMessageToChannel extends Command
{
	protected $signature = 'telegram:send-lifts-to-channel {--edit : update the last post instead of sending a new one}';

	protected $description = 'Send lifts status message to Telegram channel';

	private const MESSAGE_ID = 'lifts_channel_message_id';

	private const TEXT_HASH = 'lifts_channel_text_hash';

	public function handle(): int
	{
		$text = LiftsCommand::statusText();
		$params = [
			'chat_id' => config('services.telegram.required_channel'),
			'text' => $text,
			'parse_mode' => 'Markdown',
			'reply_markup' => LiftsCommand::channelKeyboard(),
		];

		if ($this->option('edit')) {
			return $this->edit($params);
		}

		try {
			$response = Telegram::sendMessage($params);
		} catch (Exception $e) {
			$this->error("❌ Ошибка: " . $e->getMessage());
			return self::FAILURE;
		}

		Cache::forever(self::MESSAGE_ID, $response->getMessageId());
		Cache::forever(self::TEXT_HASH, md5($text));
		$this->info("✅ Сообщение отправлено в канал! Message ID: " . $response->getMessageId());

		return self::SUCCESS;
	}

	private function edit(array $params): int
	{
		$messageId = Cache::get(self::MESSAGE_ID);
		if (!$messageId || Cache::get(self::TEXT_HASH) === md5($params['text'])) {
			return self::SUCCESS;
		}

		try {
			Telegram::editMessageText($params + ['message_id' => $messageId]);
		} catch (Exception $e) {
			if (str_contains($e->getMessage(), 'message to edit not found')) {
				// the post was deleted: stop trying until the next daily post
				Cache::forget(self::MESSAGE_ID);
			} elseif (!str_contains($e->getMessage(), 'message is not modified')) {
				$this->error("❌ Ошибка: " . $e->getMessage());
				return self::FAILURE;
			}
		}

		Cache::forever(self::TEXT_HASH, md5($params['text']));

		return self::SUCCESS;
	}
}
