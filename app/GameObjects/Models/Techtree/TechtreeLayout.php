<?php

namespace OGame\GameObjects\Models\Techtree;

class TechtreeLayout
{
    public const int ICON_SIZE = 84;
    private const int COLUMN_WIDTH = 208;
    private const int ROW_HEIGHT = 164;

    public int $width;
    public int $height;
    /** @var array<string, array{requirement: TechtreeRequirement, x: int, y: int}> */
    public array $nodes = [];
    /** @var list<array{source: string, target: string, points: list<array{int, int}>, labelY: int}> */
    public array $edges = [];

    /** @param non-empty-array<TechtreeRequirement> $requirements */
    public function __construct(array $requirements)
    {
        $unique = $relations = [];
        foreach ($requirements as $requirement) {
            $key = $requirement->key();
            if (!isset($unique[$key]) || $unique[$key]->depth < $requirement->depth) {
                $unique[$key] = $requirement;
            }
            if ($requirement->parent !== null) {
                $parent = $requirement->parent->key();
                $relations[$key][$parent] = true;
            }
        }

        $rows = [];
        foreach ($unique as $requirement) {
            $rows[$requirement->depth][] = $requirement;
        }
        $this->width = max(array_map('count', $rows)) * self::COLUMN_WIDTH;
        $this->height = (max(array_keys($rows)) + 1) * self::ROW_HEIGHT;
        foreach ($rows as $depth => $row) {
            $left = intdiv($this->width - count($row) * self::COLUMN_WIDTH, 2);
            foreach ($row as $column => $requirement) {
                $this->nodes[$requirement->key()] = [
                    'requirement' => $requirement,
                    'x' => $left + $column * self::COLUMN_WIDTH + intdiv(self::COLUMN_WIDTH, 2),
                    'y' => $depth * self::ROW_HEIGHT + intdiv(self::ROW_HEIGHT, 2),
                ];
            }
        }

        $incoming = $outgoing = $gutters = [];
        foreach ($relations as $source => $parents) {
            foreach (array_keys($parents) as $target) {
                $from = $this->nodes[$source];
                $to = $this->nodes[$target];
                if ($from['requirement']->depth > $to['requirement']->depth + 1) {
                    // Rows are centered on half-columns. The outer quarter-column clears icons in either alignment.
                    $side = $from['x'] < $to['x'] ? -1 : 1;
                    $gutters[$source][$target] = $from['x'] + $side * intdiv(self::COLUMN_WIDTH, 4);
                }
                $outgoing[$source][$target] = $gutters[$source][$target] ?? $to['x'];
                $incoming[$target][$source] = $gutters[$source][$target] ?? $from['x'];
            }
            asort($outgoing[$source]);
            $outgoing[$source] = array_flip(array_keys($outgoing[$source]));
        }

        foreach ($incoming as $target => $children) {
            asort($children);
            foreach (array_keys($children) as $index => $source) {
                $from = $this->nodes[$source];
                $to = $this->nodes[$target];
                $startX = $from['x'] + $this->portOffset($outgoing[$source][$target], count($outgoing[$source]));
                $endX = $to['x'] + $this->portOffset($index, count($children));
                $startY = $from['y'] - intdiv(self::ICON_SIZE, 2);
                $endY = $to['y'] + intdiv(self::ICON_SIZE, 2);
                $turnY = $endY + 43 + ($index % 3) * 6;
                $points = [[$startX, $startY]];
                if (isset($gutters[$source][$target])) {
                    $gutter = $gutters[$source][$target];
                    $points[] = [$startX, $startY - 32];
                    $points[] = [$gutter, $startY - 32];
                    $points[] = [$gutter, $turnY];
                } else {
                    $points[] = [$startX, $turnY];
                }
                $points[] = [$endX, $turnY];
                $points[] = [$endX, $endY];
                $this->edges[] = [
                    'source' => $source,
                    'target' => $target,
                    'points' => $points,
                    'labelY' => $endY + 19 + ($index % 2) * 17,
                ];
            }
        }
    }

    private function portOffset(int $index, int $count): int
    {
        return (int)round(self::ICON_SIZE * (($index + 0.5) / $count - 0.5));
    }
}
