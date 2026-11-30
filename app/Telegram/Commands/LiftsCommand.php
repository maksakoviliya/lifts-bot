<?php

namespace App\Telegram\Commands;

use App\Models\Lift;
use App\Services\Lifts\LiftService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Telegram\Bot\Commands\Command;
use Telegram\Bot\Keyboard\Keyboard;

class LiftsCommand extends Command
{
	protected string $name = 'lifts';

	protected string $description = 'Show lifts statuses';

	public function handle(): void
	{
		$keyboard = Keyboard::make()
			->inline()
            ->row([
                Keyboard::inlineButton([
                    'text' => '🎿 Проверить подъемники',
                    'callback_data' => 'lifts'
                ])
            ])
            ->row([
                Keyboard::inlineButton([
                    'text' => '🗳 Отметить статус подъемника',
                    'callback_data' => 'vote'
                ])
            ])
            ->row([
                Keyboard::inlineButton([
                    'text' => '📹 Посмотреть камеры',
                    'callback_data' => 'cams'
                ])
            ]);

		$this->replyWithMessage([
			'text' => self::statusText(),
			'parse_mode' => 'Markdown',
			'reply_markup' => $keyboard
		]);
	}

	/**
	 * Lifts status message shared by the command, the channel post and its refresh button
	 */
	public static function statusText(): string
	{
		$groups = Lift::query()->get()->groupBy('data.operator');
		$liftService = new LiftService();

		if ($groups->isEmpty()) {
			return "Пока нет данных о подъемниках ❗️";
		}

		$output = "🎿 *Статусы подъемников*\n";
		$parsedAt = Cache::get('lifts_parsed_at');
		$output .= "_Данные сайта: " . ($parsedAt ? $parsedAt->format('d.m.Y H:i') : 'нет') . "_";

		foreach ($groups as $key => $group) {
			$output .= "\n\n*$key:*\n";

			// shortcut: one tally query per lift (~25), fine at this size; group into one query if lifts grow
			$output .= $group->map(function ($lift) use ($liftService) {
				[$works, $stopped] = $liftService->tally($lift);
				return sprintf(
					"%s %s%s%s",
					$lift->is_active ? '🟢' : '🔴',
					self::processName($lift->name),
					$lift->votedRecently() ? ' 👥' : '',
					$works + $stopped ? " · 🗳 {$works}✅ {$stopped}❌" : ''
				);
			})->implode("\n");
		}

		if (str_contains($output, '🗳')) {
			$output .= sprintf(
				"\n\n🗳 — отметки пользователей за %s ч (работает / не работает), 👥 — статус переключен по ним. Отметить можно в боте.",
				round(config('services.lifts.vote_minutes') / 60, 1)
			);
		}

		return $output . "\n\n" . Cache::get('weather');
	}

	/**
	 * Under the channel post: refresh by hand (auto-edit only knows posts it sent), votes and cameras in the bot
	 */
	public static function channelKeyboard(): Keyboard
	{
		return Keyboard::make()
			->inline()
			->row([
				Keyboard::inlineButton([
					'text' => '🔄 Обновить статус',
					'callback_data' => 'refresh_lifts'
				])
			])
			->row([
				Keyboard::inlineButton([
					'text' => '🤖 Отметить статус и камеры — в боте',
					'url' => 'https://t.me/gesh_lifts_bot'
				])
			]);
	}

	public static function processName(string $name): string
	{
		if (Str::contains($name, 'Гондольный подъёмник')) {
			$name .= '🚠';
		}
		return trim(Str::replace(['Гондольный подъёмник', 'Кресельный подъёмник ', 'Гондольно-кресельный подъёмник ' ], '', $name));
	}
}
