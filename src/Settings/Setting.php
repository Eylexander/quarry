<?php

declare(strict_types=1);

namespace Quarry\Settings;

use Quarry\Text;

/** How one key of server.properties is explained, edited and checked. */
final readonly class Setting
{
    private const int MAX_LENGTH = 10_000;

    /** @param list<string> $options */
    public function __construct(
        public string $key,
        public string $group,
        public string $type,
        public array $options = [],
        public ?int $min = null,
        public ?int $max = null,
        private bool $isKnown = true,
    ) {}

    /** A setting whose value the form would have to change to show is edited as text. */
    public function for(string $value): self
    {
        $fits = match ($this->type) {
            'switch' => in_array($value, ['true', 'false'], true),
            'number' => self::isNumber($value),
            'select' => in_array($value, $this->options, true),
            default => true,
        };

        return $fits ? $this : new self($this->key, $this->group, 'text', isKnown: $this->isKnown);
    }

    public function label(): string
    {
        return $this->isKnown ? $this->text('label') : $this->key;
    }

    /** What is wrong with a new value, if anything. */
    public function problem(string $value): ?string
    {
        $problem = match ($this->type) {
            'switch' => in_array($value, ['true', 'false'], true) ? null : 'switch',
            'number' => self::isNumber($value) && (int) $value >= $this->min && (int) $value <= $this->max ? null : 'number',
            'select' => in_array($value, $this->options, true) ? null : 'choice',
            'motd' => mb_strlen($value) <= 2000 ? null : 'long',
            default => match (true) {
                preg_match('/[\r\n]/', $value) === 1 => 'line',
                mb_strlen($value) > self::MAX_LENGTH => 'long',
                default => null,
            },
        };

        return $problem === null ? null : Text::get("errors.setting_{$problem}", ['label' => $this->label(), 'min' => (int) $this->min, 'max' => (int) $this->max]);
    }

    /** @return array<string, mixed> */
    public function payload(string $value, bool $managed): array
    {
        $help = $this->isKnown ? $this->text('help') : '';

        return [
            'key' => $this->key,
            'type' => $this->type,
            'label' => $this->label(),
            // Not every setting needs one.
            'help' => str_contains($help, '::') ? null : ($help ?: null),
            'value' => $value,
            'managed' => $managed,
            'options' => array_map(fn (string $option): array => ['value' => $option, 'label' => $this->text('options.'.(ctype_digit($option) ? 'level_' : '').$option)], $this->options),
            'min' => $this->min,
            'max' => $this->max,
        ];
    }

    /** In language files a dot leads to another level, and a colon to another package. */
    private function text(string $which): string
    {
        [$first, $rest] = [...explode('.', $which, 2), ''];

        return Text::get('settings.'.strtr($this->key, '.', '_').'.'.$first.($rest === '' ? '' : '.'.strtr($rest, ':', '_')));
    }

    private static function isNumber(string $value): bool
    {
        return preg_match('/^-?\d{1,18}$/D', $value) === 1;
    }
}
