<?php

namespace App\Support\Nutrition;

class DiaryIntent
{
    private const CHOICES = [
        'meal_report' => 'Сообщает о новом уже съеденном приёме или перекусе. Вопрос, планы, отрицание перекуса и добавление к уже записанному приёму сюда не относятся.',
        'add_food' => 'Добавляет названные продукты к существующему приёму или к фото в черновике. Примеры: «Добавь в завтрак печенье» и «Добавил пол груши».',
        'correct_draft' => 'Отвечает на уточнение о фото или поправляет продукт, способ приготовления или порцию в открытом черновике.',
        'correct_meal' => 'Поправляет состав уже сохранённого приёма или явно просит пересчитать его оценку. Когда уточнение относится к открытому фото, выбирай correct_draft.',
        'move_photo' => 'Указывает, к какому приёму прикрепить уже присланное фото. Новых продуктов в просьбе нет.',
        'cancel_meal' => 'Прямо просит отменить записанный приём без пересъёмки. Поправка ингредиентов сюда не относится.',
        'replace_photo' => 'Просит отменить записанный приём и явно собирается прислать другое фото.',
        'start_chat' => 'Прямо предлагает поговорить, поболтать или обсудить тему в разговорном режиме.',
        'continue_chat' => 'Продолжает текущий разговор, отвечает на заданный вопрос или обсуждает варианты без просьбы изменить дневник.',
        'question' => 'Вопрос о питании, программе или будущем приёме, включая «можно перекусить?» и «что лучше съесть?».',
        'other' => 'Приветствие, болтовня, статус или другое сообщение без действия с дневником.',
        'unclear' => 'По сообщению и контексту непонятно, какое действие нужно.',
    ];

    public static function classify(string $text, bool $hasDraft, bool $replyToDiary, ?string $draftQuestion, ?array $conversation = null): string
    {
        $options = self::CHOICES;
        unset($options[$conversation === null ? 'continue_chat' : 'start_chat']);
        if (! $hasDraft) {
            unset($options['correct_draft']);
        }

        $context = json_encode([
            'message' => $text,
            'has_open_draft' => $hasDraft,
            'is_reply_to_photo_or_diary_card' => $replyToDiary,
            'question_about_draft' => $draftQuestion,
            'active_conversation' => $conversation,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $answer = OpenAI::decide($context,
            'Определи, к какому действию относится реплика. При активном разговоре короткий ответ на вопрос бота продолжает разговор. Распознай смысл реплики, даже если упомянутый приём или фото ещё нужно найти. При двух правдоподобных действиях выбери unclear.',
            array_map(fn (string $value, string $description) => ['value' => $value, 'description' => $description], array_keys($options), $options),
        );

        $choice = $answer['choice'] ?? null;
        if (! is_string($choice) || ! isset($options[$choice]) || ! is_array($answer['probabilities'] ?? null)) {
            return 'unclear';
        }
        $probabilities = collect($answer['probabilities'])->filter(fn ($row) => is_array($row) && is_numeric($row['probability'] ?? null));
        $winner = (float) ($probabilities->firstWhere('value', $choice)['probability'] ?? 0);
        $runnerUp = (float) $probabilities->reject(fn (array $row) => ($row['value'] ?? null) === $choice)->max('probability');

        $minimum = in_array($choice, ['cancel_meal', 'replace_photo'], true) ? 0.70 : 0.50;

        return $winner >= $minimum && $winner - $runnerUp >= 0.20 ? $choice : 'unclear';
    }
}
