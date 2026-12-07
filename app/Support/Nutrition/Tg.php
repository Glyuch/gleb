<?php

namespace App\Support\Nutrition;

/**
 * Мелкие помощники для разбора входящих Telegram-апдейтов.
 */
class Tg
{
    /**
     * Идентификатор чата-источника апдейта (личка или группа), либо null.
     *
     * @param  array<string, mixed>  $update
     */
    public static function chatId(array $update): ?int
    {
        $id = $update['callback_query']['message']['chat']['id']
            ?? $update['message']['chat']['id']
            ?? null;

        return $id === null ? null : (int) $id;
    }

    public static function threadId(array $message): int
    {
        return max(0, (int) ($message['message_thread_id'] ?? 0));
    }

    public static function messageText(array $message): string
    {
        foreach (['text', 'caption'] as $field) {
            if (is_string($message[$field] ?? null) && trim($message[$field]) !== '') {
                return trim($message[$field]);
            }
        }

        return mb_substr(trim(self::visibleText($message['rich_message']['blocks'] ?? [], "\n")), 0, 12000);
    }

    private static function visibleText(mixed $node, string $separator = '', int $depth = 0): string
    {
        if (is_string($node)) {
            return $node;
        }
        if (! is_array($node) || $depth > 18) {
            return '';
        }
        if (array_is_list($node)) {
            return implode($separator, array_map(fn (mixed $part) => self::visibleText($part, '', $depth + 1), $node));
        }

        $parts = [];
        foreach (['text', 'title', 'summary', 'code', 'caption', 'blocks', 'items', 'rows', 'cells'] as $field) {
            if (isset($node[$field])) {
                $blockSeparator = in_array($field, ['blocks', 'items', 'rows'], true) ? "\n" : '';
                $parts[] = self::visibleText($node[$field], $blockSeparator, $depth + 1);
            }
        }

        return implode("\n", array_filter($parts, fn (string $part) => $part !== ''));
    }
}
