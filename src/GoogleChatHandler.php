<?php

namespace FbisTech\GoogleChatLogger;

use Illuminate\Support\Facades\Http;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;

class GoogleChatHandler extends AbstractProcessingHandler
{
    protected string $webhookUrl;

    // Same colour scheme Slack uses for attachment bars
    protected const LEVEL_COLORS = [
        'DEBUG'     => '#808080',
        'INFO'      => '#2EB67D',
        'NOTICE'    => '#2EB67D',
        'WARNING'   => '#ECB22E',
        'ERROR'     => '#E01E5A',
        'CRITICAL'  => '#E01E5A',
        'ALERT'     => '#E01E5A',
        'EMERGENCY' => '#E01E5A',
    ];

    protected ?string $username;

    public function __construct(
        string $webhookUrl,
        ?string $username = null,
        int|string|Level $level = Level::Error,
        bool $bubble = true
    ) {
        parent::__construct($level, $bubble);
        $this->webhookUrl = $webhookUrl;
        $this->username = $username;
    }

    protected function write(LogRecord $record): void
    {
        if (empty($this->webhookUrl)) {
            return;
        }

        $title = $this->username
            ?: strtoupper(config('app.env') . '-' . config('app.name') . ' LOG');
        $level = $record->level->getName();
        $color = self::LEVEL_COLORS[$level] ?? '#E01E5A';

        $widgets = [
            $this->field('Message', e(mb_strimwidth($record->message, 0, 3000, '...'))),
            $this->field('Level', "<font color=\"{$color}\"><b>{$level}</b></font>"),
        ];

        if (!empty($record->context)) {
            $context = mb_strimwidth(
                json_encode($this->normalize($record->context), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR),
                0,
                3000,
                '...'
            );

            $widgets[] = $this->field('Context', '<pre>' . e($context) . '</pre>');
        }

        $widgets[] = [
            'textParagraph' => [
                'text' => "<font color=\"#808080\">{$title} | {$record->datetime->format('M jS, g:i A')}</font>",
            ],
        ];

        try {
            Http::timeout(3)->post($this->webhookUrl, [
                'cardsV2' => [[
                    'cardId' => 'log-' . uniqid(),
                    'card'   => [
                        'sections' => [['widgets' => $widgets]],
                    ],
                ]],
            ]);
        } catch (\Throwable) {
            // Silently ignore webhook failures so logging never crashes the app
        }
    }

    /**
     * Recursively convert context values into JSON-friendly data.
     * Throwables have no public properties, so json_encode() would render them as {}.
     */
    protected function normalize(mixed $value, int $depth = 0): mixed
    {
        if ($depth > 9) {
            return '[max depth reached]';
        }

        if ($value instanceof \Throwable) {
            return $this->normalizeException($value);
        }

        if (is_array($value)) {
            return array_map(fn ($v) => $this->normalize($v, $depth + 1), $value);
        }

        if ($value instanceof \JsonSerializable) {
            return $this->normalize($value->jsonSerialize(), $depth + 1);
        }

        if ($value instanceof \Stringable) {
            return (string) $value;
        }

        if (is_object($value)) {
            $vars = get_object_vars($value);

            return $vars
                ? ['class' => get_class($value)] + $this->normalize($vars, $depth + 1)
                : '[object ' . get_class($value) . ']';
        }

        return $value;
    }

    protected function normalizeException(\Throwable $e, int $depth = 0): array
    {
        $data = [
            'class'   => get_class($e),
            'message' => $e->getMessage(),
            'code'    => $e->getCode(),
            'file'    => $e->getFile() . ':' . $e->getLine(),
            'trace'   => array_slice(
                array_map(
                    fn ($frame) => isset($frame['file'])
                        ? $frame['file'] . ':' . ($frame['line'] ?? '?')
                        : ($frame['class'] ?? '') . ($frame['type'] ?? '') . ($frame['function'] ?? ''),
                    $e->getTrace()
                ),
                0,
                10
            ),
        ];

        if ($e->getPrevious() && $depth < 3) {
            $data['previous'] = $this->normalizeException($e->getPrevious(), $depth + 1);
        }

        return $data;
    }

    protected function field(string $label, string $value): array
    {
        return [
            'textParagraph' => [
                'text' => "<b>{$label}</b><br>{$value}",
            ],
        ];
    }
}
