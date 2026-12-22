<?php

declare(strict_types=1);

namespace App\Application\Engine\Override;

use Symfony\Component\Uid\Uuid;

/**
 * The buttons of the notification sent when a room empties during a boost. The action id Home Assistant sends
 * back names the boost, so a late answer never acts on another one.
 */
enum BoostDepartureAnswer: string
{
    case Keep = 'keep';
    case End = 'end';

    private const string PREFIX = 'HA_CLIMATE_BOOST_';

    public function actionFor(Uuid $boost): string
    {
        return self::PREFIX.strtoupper($this->value.'_'.str_replace('-', '', $boost->toRfc4122()));
    }

    /**
     * @return array{self, Uuid}|null the answer and the boost it is about, null when the action is not one of ours
     */
    public static function parse(string $action): ?array
    {
        if (1 !== preg_match('/^'.self::PREFIX.'(KEEP|END)_([0-9A-F]{32})$/D', $action, $matches)) {
            return null;
        }

        return [self::from(strtolower($matches[1])), Uuid::fromBinary((string) hex2bin($matches[2]))];
    }
}
