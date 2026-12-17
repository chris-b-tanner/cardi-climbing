<?php

namespace App\Service;

use App\Entity\Note;
use App\Entity\User;
use App\Repository\AssetRepository;
use App\Repository\AttendeeRepository;
use App\Repository\PurchaseOrderRepository;
use App\Repository\EventRepository;
use App\Repository\ProductRepository;
use App\Repository\SalesOrderRepository;
use App\Repository\TaskRepository;
use App\Repository\UserRepository;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/** Turns a Note's noteableType/noteableId into a human label and an admin URL, for the Actions report and the assignment-notification email. */
class NoteableResolver
{
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly AttendeeRepository $attendeeRepository,
        private readonly EventRepository $eventRepository,
        private readonly ProductRepository $productRepository,
        private readonly SalesOrderRepository $salesOrderRepository,
        private readonly AssetRepository $assetRepository,
        private readonly PurchaseOrderRepository $purchaseOrderRepository,
        private readonly TaskRepository $taskRepository,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {}

    /**
     * $withCompany names people as User::getDisplayNameWithCompany() in the label — for callers
     * that show only the label (Recent updates). Off by default because the Actions page and the
     * note emails already print `company` on its own line beneath the label.
     *
     * `person` is the User the note is about — the member, the booker, or the sale's customer — for
     * callers that need more than their name (e.g. their Tag entities, for coloured badges); absent
     * for event/product/asset/purchase order notes and deleted records.
     *
     * @return array{label: string, url: ?string, company?: ?string, tags?: string[], person?: User}
     */
    public function resolve(Note $note, bool $absolute = false, bool $withCompany = false): array
    {
        $id = $note->getNoteableId();

        return match ($note->getNoteableType()) {
            Note::TYPE_MEMBER => $this->resolveMember($id, $absolute, $withCompany),
            Note::TYPE_ATTENDEE => $this->resolveAttendee($id, $absolute, $withCompany),
            Note::TYPE_EVENT => $this->resolveEvent($id, $absolute),
            Note::TYPE_PRODUCT => $this->resolveProduct($id, $absolute),
            Note::TYPE_ORDER => $this->resolveOrder($id, $absolute),
            Note::TYPE_ASSET => $this->resolveAsset($id, $absolute),
            Note::TYPE_PURCHASE_ORDER => $this->resolvePurchaseOrder($id, $absolute),
            Note::TYPE_TASK => $this->resolveTask($id, $absolute),
            default => ['label' => 'Unknown record', 'url' => null],
        };
    }

    private function resolveMember(int $id, bool $absolute, bool $withCompany): array
    {
        $user = $this->userRepository->find($id);
        if (!$user) {
            return ['label' => 'Member #' . $id . ' (deleted)', 'url' => null];
        }

        return [
            'label'   => $withCompany ? $user->getDisplayNameWithCompany() : $user->getDisplayName(),
            'url'     => $this->url('app_admin_user_show', ['id' => $id], $absolute),
            'company' => $user->getCompany(),
            'tags'    => $this->tagNames($user),
            'person'  => $user,
        ];
    }

    private function resolveAttendee(int $id, bool $absolute, bool $withCompany): array
    {
        $attendee = $this->attendeeRepository->find($id);
        if (!$attendee) {
            return ['label' => 'Booking #' . $id . ' (deleted)', 'url' => null];
        }

        $person = $attendee->getUser();

        return [
            'label' => ($withCompany ? $person->getDisplayNameWithCompany() : $person->getDisplayName()) . ' — ' . $attendee->getEvent()->getTitle(),
            'url'   => $this->url('app_admin_booking_edit', ['id' => $id], $absolute),
            'tags'   => $this->tagNames($person),
            'person' => $person,
        ];
    }

    private function resolveEvent(int $id, bool $absolute): array
    {
        $event = $this->eventRepository->find($id);
        if (!$event) {
            return ['label' => 'Event #' . $id . ' (deleted)', 'url' => null];
        }

        return [
            'label' => $event->getTitle() . ' — ' . $event->getDate()->format('d M Y'),
            'url'   => $this->url('app_admin_event_show', ['id' => $id], $absolute),
        ];
    }

    private function resolveProduct(int $id, bool $absolute): array
    {
        $product = $this->productRepository->find($id);
        if (!$product) {
            return ['label' => 'Product #' . $id . ' (deleted)', 'url' => null];
        }

        return [
            'label' => $product->getName() . ($product->getVariantValue() ? ' (' . $product->getVariantValue() . ')' : ''),
            'url'   => $this->url('app_admin_settings_product_edit', ['id' => $id], $absolute),
        ];
    }

    private function resolveOrder(int $id, bool $absolute): array
    {
        $order = $this->salesOrderRepository->find($id);
        if (!$order) {
            return ['label' => 'Sale #' . $id . ' (deleted)', 'url' => null];
        }

        return [
            'label' => 'Sale #' . $id,
            'url'   => $this->url('app_admin_sale_show', ['id' => $id], $absolute),
            'tags'   => $this->tagNames($order->getUser()),
            'person' => $order->getUser(),
        ];
    }

    private function resolveAsset(int $id, bool $absolute): array
    {
        $asset = $this->assetRepository->find($id);
        if (!$asset) {
            return ['label' => 'Asset #' . $id . ' (deleted)', 'url' => null];
        }

        return [
            'label' => $asset->getName() . ($asset->getLocation() ? ' — ' . $asset->getLocation() : ''),
            'url'   => $this->url('app_admin_asset_show', ['id' => $id], $absolute),
        ];
    }

    private function resolvePurchaseOrder(int $id, bool $absolute): array
    {
        $purchaseOrder = $this->purchaseOrderRepository->find($id);
        if (!$purchaseOrder) {
            return ['label' => 'Purchase order #' . $id . ' (deleted)', 'url' => null];
        }

        return [
            'label' => $purchaseOrder->getNumber() . ' — ' . $purchaseOrder->getSupplier()->getSupplierName(),
            'url'   => $this->url('app_admin_purchase_order_show', ['id' => $id], $absolute),
        ];
    }

    private function resolveTask(int $id, bool $absolute): array
    {
        $task = $this->taskRepository->find($id);
        if (!$task || !$task->getBoard()) {
            return ['label' => 'Task #' . $id . ' (deleted)', 'url' => null];
        }

        return [
            'label' => $task->getTitle() . ' — ' . $task->getBoard()->getName(),
            'url'   => $this->url('app_admin_plan_board', ['id' => $task->getBoard()->getId()], $absolute) . '#task-' . $id,
        ];
    }

    private function url(string $route, array $params, bool $absolute): string
    {
        return $this->urlGenerator->generate($route, $params, $absolute ? UrlGeneratorInterface::ABSOLUTE_URL : UrlGeneratorInterface::ABSOLUTE_PATH);
    }

    /** @return string[] */
    private function tagNames(User $user): array
    {
        return array_map(static fn ($tag) => $tag->getName(), $user->getTags()->toArray());
    }
}
