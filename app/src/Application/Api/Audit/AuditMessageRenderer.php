<?php

declare(strict_types=1);

namespace App\Application\Api\Audit;

use App\Application\Api\ApiTime;
use App\Infrastructure\Persistence\Entity\AuditEntry;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Turns an audit entry into a sentence: its message key is an ICU message of the `audit` translation domain and
 * its parameters feed it. Parameters that are instants (ISO 8601) are shown in local time: `H:i` for today, the
 * date and time otherwise. A key nobody translated is shown as is; a parameter the message needs and the entry lacks leaves its
 * placeholder.
 *
 * An automatic action carries its explanation in its parameters: the reason (`reason` and its own parameters
 * prefixed with `reason_`) and the trigger (`trigger`, `trigger_*`). They are worded by `audit.explanation.reason`
 * and `audit.explanation.trigger` and appended to the message as sentences of their own.
 */
final readonly class AuditMessageRenderer
{
    private const string INSTANT = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})$/D';

    public function __construct(
        private TranslatorInterface $translator,
        private TranslatorBagInterface $translations,
        private ApiTime $time,
        private ClockInterface $clock,
    ) {
    }

    public function render(AuditEntry $entry, string $locale): string
    {
        $key = $entry->getMessageKey();
        // Without this check the translator would "translate" an unknown key by replacing the parameter names in it.
        if (!$this->translations->getCatalogue($locale)->has($key, 'audit')) {
            return $key;
        }

        $params = $entry->getParams();
        $message = $this->translator->trans($key, $this->parameters($params, $locale), 'audit', $locale);
        $explanation = $this->explanation($params, $locale);

        return [] === $explanation ? $message : self::sentence($message).' '.implode(' ', $explanation);
    }

    /**
     * The sentences that explain the entry: its reason, then its trigger.
     *
     * @param array<string, mixed> $params
     *
     * @return list<string>
     */
    private function explanation(array $params, string $locale): array
    {
        $sentences = [];
        if (\is_string($params['reason'] ?? null)) {
            // Older entries kept the reason code with its prefix; its parameters were not prefixed.
            $reason = ['reason' => preg_replace('/^reason\./', '', $params['reason']) ?? $params['reason']];
            foreach ($params as $name => $value) {
                if (str_starts_with($name, 'reason_')) {
                    $reason[substr($name, \strlen('reason_'))] = $value;
                }
            }
            $sentences[] = $this->translator->trans('audit.explanation.reason', $this->parameters([...$params, ...$reason], $locale), 'audit', $locale);
        }
        if (\is_string($params['trigger'] ?? null)) {
            $sentences[] = $this->translator->trans('audit.explanation.trigger', $this->parameters($params, $locale), 'audit', $locale);
        }

        return $sentences;
    }

    /**
     * The message as a sentence, so that the explanation can follow it.
     */
    private static function sentence(string $message): string
    {
        $message = rtrim($message);

        return '' === $message || \in_array(mb_substr($message, -1), ['.', '!', '?', '…'], true) ? $message : $message.'.';
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, string|int|float>
     */
    private function parameters(array $params, string $locale): array
    {
        $converted = [];
        foreach ($params as $name => $value) {
            $converted[$name] = match (true) {
                \is_int($value), \is_float($value) => $value,
                \is_string($value) => $this->text($value, $locale),
                \is_bool($value) => $value ? 'true' : 'false',
                default => '',
            };
        }

        return $converted;
    }

    private function text(string $value, string $locale): string
    {
        if (1 !== preg_match(self::INSTANT, $value)) {
            return $value;
        }

        try {
            $instant = new \DateTimeImmutable($value);
        } catch (\Exception) {
            return $value;
        }

        $zone = $this->time->zone();
        $local = $instant->setTimezone($zone);
        if ($local->format('Y-m-d') === $this->clock->now()->setTimezone($zone)->format('Y-m-d')) {
            return $local->format('H:i');
        }

        return $local->format('fr' === $locale ? 'd/m/Y H:i' : 'Y-m-d H:i');
    }
}
