<?php

declare(strict_types=1);

namespace App\Application\Engine\Notification;

use App\Application\Engine\Audit\AuditLogger;
use App\Application\Engine\Configuration\ConfigurationRepository;
use App\Application\Port\HomeAssistant\HomeAssistantException;
use App\Application\Port\HomeAssistant\HomeAssistantGatewayInterface;
use App\Domain\Room\RoomId;
use App\Infrastructure\Persistence\Entity\NotificationTarget;
use App\Infrastructure\Persistence\Enum\ActorType;
use App\Infrastructure\Persistence\Enum\NotificationType;
use App\Infrastructure\Persistence\Repository\NotificationTargetRepository;
use App\Infrastructure\Persistence\Repository\NotificationTypeSettingRepository;
use Psr\Log\LoggerInterface;

/**
 * Sends a notification to every enabled destination (a Home Assistant `notify.*` service), provided its type
 * is enabled. A type with no setting row counts as enabled. A destination that fails is logged and audited,
 * and never prevents the others from being served nor the engine from carrying on.
 *
 * Nothing is sent while HA Climate is paused (the caller keeps the notification pending). The test
 * notification is an explicit request of the user and is still sent.
 */
final readonly class NotificationService
{
    public const string TEST_TYPE = 'test';

    public function __construct(
        private HomeAssistantGatewayInterface $gateway,
        private NotificationTypeSettingRepository $types,
        private NotificationTargetRepository $targets,
        private NotificationTexts $texts,
        private AuditLogger $audit,
        private LoggerInterface $logger,
        private ConfigurationRepository $configuration,
    ) {
    }

    /**
     * @param array<string, scalar|null>                            $params the values of the type's message (see translations/notifications+intl-icu.*.yaml)
     * @param (\Closure(string $locale): array<string, mixed>)|null $data   what is specific to the platform of the destinations (`data` of the service: buttons, tag...), in the given language
     *
     * @return bool whether at least one destination received the notification
     */
    public function notify(NotificationType $type, array $params, ?RoomId $room = null, ?\Closure $data = null): bool
    {
        if ($this->configuration->isPaused()) {
            return false;
        }

        $setting = $this->types->findOneByType($type);
        if (null !== $setting && !$setting->isEnabled()) {
            return false;
        }

        $targets = $this->targets->findEnabled();
        if ([] === $targets) {
            return false;
        }

        [$delivered] = $this->deliver($targets, $type->value, function (string $locale) use ($type, $params, $data): array {
            $content = ['title' => $this->texts->title($type, $params, $locale), 'message' => $this->texts->message($type, $params, $locale)];

            return null === $data ? $content : [...$content, 'data' => $data($locale)];
        }, $room);

        return $delivered > 0;
    }

    /**
     * Sends a test notification to every enabled destination, whatever the enabled notification types.
     *
     * @return array{sent: int, failed: int}|null null when no destination is enabled
     */
    public function sendTest(): ?array
    {
        $targets = $this->targets->findEnabled();
        if ([] === $targets) {
            return null;
        }

        [$delivered, $failed] = $this->deliver($targets, self::TEST_TYPE, fn (string $locale): array => [
            'title' => $this->texts->testTitle($locale),
            'message' => $this->texts->testMessage($locale),
        ], null);

        return ['sent' => $delivered, 'failed' => $failed];
    }

    /**
     * @param list<NotificationTarget>                                                                     $targets
     * @param \Closure(string $locale): array{title: string, message: string, data?: array<string, mixed>} $content what to send, in the language of each destination
     *
     * @return array{int, int} how many destinations received the notification, and how many failed
     */
    private function deliver(array $targets, string $type, \Closure $content, ?RoomId $room): array
    {
        $delivered = 0;
        $failed = 0;
        foreach ($targets as $target) {
            $service = $target->getService();
            $serviceData = $content($this->texts->locale($target->getLocale()));
            try {
                $this->gateway->callService('notify', substr($service, \strlen('notify.')), $serviceData);
            } catch (HomeAssistantException $e) {
                $this->logger->error('Notification {type} to {service} failed: {message}', ['type' => $type, 'service' => $service, 'message' => $e->getMessage()]);
                $this->audit->log(ActorType::System, 'notification', 'audit.notification.failed', [
                    'type' => $type,
                    'target' => $service,
                    'error' => $e->getMessage(),
                ], $room);
                ++$failed;

                continue;
            }

            ++$delivered;
            $this->audit->log(ActorType::System, 'notification', 'audit.notification.sent', [
                'type' => $type,
                'target' => $service,
            ], $room, ['title' => $serviceData['title'], 'message' => $serviceData['message']]);
        }

        return [$delivered, $failed];
    }
}
