<?php

declare(strict_types=1);

namespace App\Telegram\Callbacks;

use App\Models\Lift;
use App\Models\User;
use App\Services\Lifts\LiftService;
use App\Telegram\Commands\LiftsCommand;
use Exception;
use Illuminate\Support\Facades\Log;
use Telegram\Bot\Laravel\Facades\Telegram;
use Telegram\Bot\Objects\CallbackQuery;

/**
 * Users report what they see on the spot, edited in place in one message:
 *   vote          -> list of lifts
 *   vote:{id}     -> lift card with "works" / "doesn't work" buttons
 *   vote:{id}:1|0 -> the vote, then the card again with fresh counts
 */
final class LiftVoteCallback
{
    public function __construct(private readonly LiftService $liftService = new LiftService())
    {
    }

    public function handle(CallbackQuery $callbackQuery): void
    {
        [, $liftId, $answer] = explode(':', $callbackQuery->data) + [null, null, null];
        $lift = $liftId === null ? null : Lift::query()->find((int) $liftId);

        $notice = null;
        if ($lift && $answer !== null) {
            $notice = $this->vote($lift, (int) $callbackQuery->from->id, $answer === '1');
            $lift->refresh();
        }

        $this->answer($callbackQuery->id, $notice);
        $this->edit($callbackQuery, ...($lift ? $this->card($lift) : $this->list()));
    }

    private function vote(Lift $lift, int $telegramId, bool $isActive): string
    {
        // UsersService creates the user on every private update before we get here
        $user = User::query()->where('telegram_id', $telegramId)->first();
        if (!$user) {
            return 'Отмечать статус можно в личке с ботом';
        }

        $wasActive = $lift->is_active;
        if ($this->liftService->vote($lift, $user->id, $isActive) === null) {
            return 'Статус этого подъемника закреплен администратором';
        }

        return match (true) {
            $lift->is_active !== $wasActive => '✅ Статус переключен, спасибо!',
            $isActive === $wasActive => '👍 Спасибо, статус подтвержден',
            default => '🗳 Голос учтен. Статус сменится, когда это подтвердят еще пользователи',
        };
    }

    /** @return array{string, array} */
    private function list(): array
    {
        $rows = Lift::query()->orderBy('name')->get()->map(fn (Lift $lift) => [[
            'text' => ($lift->is_active ? '🟢 ' : '🔴 ') . LiftsCommand::processName($lift->name),
            'callback_data' => "vote:$lift->id",
        ]])->all();
        $rows[] = [['text' => '⬅️ К статусам', 'callback_data' => 'lifts']];

        return ["🗳 *Какой подъемник отметить?*\n\nВыбери подъемник и скажи, работает ли он сейчас.", $rows];
    }

    /** @return array{string, array} */
    private function card(Lift $lift): array
    {
        [$works, $stopped] = $this->liftService->tally($lift);
        $hours = round(config('services.lifts.vote_minutes') / 60, 1);

        $text = sprintf(
            "*%s*\n\nСейчас: %s%s\nОтметки за %s ч: 🟢 %d · 🔴 %d\n\nЧто видишь на месте? Нужно %d отметки, чтобы сменить статус.",
            LiftsCommand::processName($lift->name),
            $lift->is_active ? '🟢 работает' : '🔴 не работает',
            $lift->votedRecently() ? ' (по отметкам пользователей)' : '',
            $hours,
            $works,
            $stopped,
            config('services.lifts.vote_threshold'),
        );

        return [$text, [
            [
                ['text' => '🟢 Работает', 'callback_data' => "vote:$lift->id:1"],
                ['text' => '🔴 Не работает', 'callback_data' => "vote:$lift->id:0"],
            ],
            [['text' => '⬅️ К списку', 'callback_data' => 'vote']],
        ]];
    }

    private function answer(string $callbackQueryId, ?string $text): void
    {
        try {
            Telegram::answerCallbackQuery(['callback_query_id' => $callbackQueryId] + ($text ? ['text' => $text, 'show_alert' => false] : []));
        } catch (Exception $e) {
            Log::warning('Failed to answer callback query: ' . $e->getMessage());
        }
    }

    private function edit(CallbackQuery $callbackQuery, string $text, array $keyboard): void
    {
        try {
            Telegram::editMessageText([
                'chat_id' => $callbackQuery->message->chat->id,
                'message_id' => $callbackQuery->message->messageId,
                'text' => $text,
                'parse_mode' => 'Markdown',
                'reply_markup' => json_encode(['inline_keyboard' => $keyboard]),
            ]);
        } catch (Exception $e) {
            // "message is not modified" when a vote changes nothing on the card
            Log::warning('Failed to edit vote message: ' . $e->getMessage());
        }
    }
}
