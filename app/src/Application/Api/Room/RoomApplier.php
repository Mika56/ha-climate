<?php

declare(strict_types=1);

namespace App\Application\Api\Room;

use App\Application\Api\Input\PresenceSignalRequest;
use App\Application\Api\Input\RoomRequest;
use App\Domain\Climate\HvacMode;
use App\Domain\HomeAssistant\EntityId;
use App\Domain\Room\PresenceSignal;
use App\Infrastructure\Persistence\Entity\Preset;
use App\Infrastructure\Persistence\Entity\Room;
use App\Infrastructure\Persistence\Entity\Schedule;

/**
 * Makes a room entity match a validated {@see RoomRequest}: the request replaces the whole aggregate, so
 * devices and preset temperatures that are not in it are removed and the others are updated in place.
 */
final readonly class RoomApplier
{
    /**
     * @param array<string, Preset> $presets every preset by key; the request only refers to existing ones
     */
    public function apply(Room $room, RoomRequest $request, ?Schedule $heatingSchedule, ?Schedule $coolingSchedule, array $presets): void
    {
        $room->rename(trim($request->name));
        $room->linkToArea($request->areaId);
        $room->configureSensors($request->temperatureSensor, self::signals($request->signals()), $request->openings);
        $room->configureStopSignals(self::signals($request->stopSignals));
        $room->configureDelays($request->vacancyDelaySeconds, $request->windowCutDelaySeconds, $request->windowNotifyDelaySeconds, $request->minimumPresenceSeconds);
        $room->changeBoostOnDeparture($request->boostOnDeparture);
        $room->configurePreheat($request->preheatEnabled, $request->preheatMaxMinutes);
        $room->assignSchedule(HvacMode::Heat, $heatingSchedule);
        $room->assignSchedule(HvacMode::Cool, $coolingSchedule);

        $this->syncDevices($room, $request);
        $this->syncPresetTemperatures($room, $request, $presets);
        // A backup from before the off setting may lack some; the API checker lets none through.
        $room->switchOffMissingPresets($presets);
    }

    /**
     * @param list<PresenceSignalRequest> $signals
     *
     * @return list<PresenceSignal>
     */
    private static function signals(array $signals): array
    {
        return array_map(static fn (PresenceSignalRequest $signal): PresenceSignal => new PresenceSignal(new EntityId($signal->entityId), $signal->kind, $signal->threshold, $signal->value), $signals);
    }

    private function syncDevices(Room $room, RoomRequest $request): void
    {
        $wanted = [];
        foreach ($request->devices as $device) {
            $wanted[$device->entityId] = $device;
        }

        foreach ($room->getDevices()->toArray() as $existing) {
            $device = $wanted[$existing->getEntityId()] ?? null;
            if (null === $device) {
                $room->removeDevice($existing);

                continue;
            }

            $existing->changeRole($device->role);
            $existing->configureAntiCycling($device->minOnSeconds, $device->minOffSeconds, $device->hysteresis);
            unset($wanted[$existing->getEntityId()]);
        }

        foreach ($wanted as $device) {
            $room->addDevice($device->entityId, $device->role, $device->minOnSeconds, $device->minOffSeconds, $device->hysteresis);
        }
    }

    /**
     * @param array<string, Preset> $presets
     */
    private function syncPresetTemperatures(Room $room, RoomRequest $request, array $presets): void
    {
        /** @var array<string, float|null> $wanted indexed by "<preset key>/<mode>", null when off */
        $wanted = [];
        foreach ($request->presetTemperatures as $entry) {
            foreach ([HvacMode::Heat, HvacMode::Cool] as $mode) {
                if ($entry->isSet($mode)) {
                    $wanted[$entry->preset.'/'.$mode->value] = $entry->isOff($mode) ? null : $entry->temperature($mode);
                }
            }
        }

        foreach ($room->getPresetTemperatures()->toArray() as $existing) {
            $key = $existing->getPreset()->getKey().'/'.$existing->getMode()->value;
            if (!\array_key_exists($key, $wanted)) {
                $room->removePresetTemperature($existing);

                continue;
            }

            $existing->changeTemperature($wanted[$key]);
            unset($wanted[$key]);
        }

        foreach ($wanted as $key => $temperature) {
            [$presetKey, $mode] = explode('/', $key, 2);
            $room->setPresetTemperature($presets[$presetKey], HvacMode::from($mode), $temperature);
        }
    }
}
