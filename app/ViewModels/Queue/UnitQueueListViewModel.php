<?php

namespace OGame\ViewModels\Queue;

use OGame\ViewModels\Queue\Abstracts\QueueListViewModel;

/**
 * The unit queue (shipyard + defense) shares the building queue's item cap:
 * one item building + four queued. It used to be unlimited, which let build
 * orders stack indefinitely while the building queue sat at its cap — the
 * cap paces production the way the original game does.
 */
class UnitQueueListViewModel extends QueueListViewModel
{
    /**
     * List of queue items.
     *
     * @var array<UnitQueueViewModel>
     */
    public array $queue;

    /**
     * Returns the item in the queue that is currently building.
     *
     * @return UnitQueueViewModel|null
     */
    public function getCurrentlyBuildingFromQueue(): UnitQueueViewModel|null
    {
        // Return the first item in the queue if exists.
        if (count($this->queue) > 0) {
            return $this->queue[0];
        }

        return null;
    }

    /**
     * Returns the items in the queue that are queued.
     *
     * @return array<UnitQueueViewModel>
     */
    public function getQueuedFromQueue(): array
    {
        $queued = [];
        // Everything except the first
        for ($i = 1, $iMax = count($this->queue); $i < $iMax; $i++) {
            $queued[] = $this->queue[$i];
        }

        return $queued;
    }
}
