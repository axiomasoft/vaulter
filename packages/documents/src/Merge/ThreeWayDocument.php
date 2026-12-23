<?php

declare(strict_types=1);

namespace Vaulter\Documents\Merge;

/**
 * Pure three-way merge for structured block documents (PHP counterpart of `@vaulter/vue` threeWay.ts).
 * Operates strictly in UTF-16 code unit coordinates to match TipTap / ProseMirror / JS.
 */
final class ThreeWayDocument
{
    /**
     * @param  array<string, mixed>|null $base
     * @param  array<string, mixed>      $local
     * @param  array<string, mixed>      $remote
     * @return array<string, mixed>
     */
    public function merge(?array $base, array $local, array $remote): array
    {
        if (($remote['canEdit'] ?? true) === false) {
            return $this->blocked('permission_denied');
        }
        if (array_key_exists('workspaceId', $remote) && ($base['workspaceId'] ?? null) !== $remote['workspaceId']) {
            return $this->blocked('scope_mismatch');
        }
        if (($remote['protocol'] ?? null) === 'yjs' || ($remote['writeMode'] ?? null) === 'journal') {
            return $this->blocked('requires_live_owner');
        }
        if (($remote['pending'] ?? false) === true) {
            return $this->blocked('pending_checkpoint');
        }
        if (isset($remote['schemaVersion']) && (int) $remote['schemaVersion'] > 2) {
            return $this->copy('unsupported_schema');
        }
        if ($base === null) {
            return $this->copy('base_unavailable');
        }
        if (isset($remote['generation']) && (int) $remote['generation'] !== (int) ($base['generation'] ?? 1)) {
            return $this->conflict('generation_changed');
        }

        $isDocx = ($base['format'] ?? null) === 'docx'
            || ($local['format'] ?? null) === 'docx'
            || ($remote['format'] ?? null) === 'docx';

        if ($isDocx) {
            $localOrigin = $local['origin'] ?? null;
            $remoteOrigin = $remote['origin'] ?? null;
            if (
                (array_key_exists('origin', $local) && $localOrigin === null)
                || (array_key_exists('origin', $remote) && $remoteOrigin === null)
                || (array_key_exists('origin', $base) && $localOrigin !== $base['origin'])
            ) {
                return $this->copy('unmapped_origin');
            }
            if (($local['coverage'] ?? null) === 'blocked' || ($remote['coverage'] ?? null) === 'blocked') {
                return $this->blocked('unsafe_import', [[
                    'code' => 'DOCX_BLOCKED',
                    'location' => 'document',
                    'severity' => 'blocking',
                    'action' => 'blocked',
                ]]);
            }
            if (($local['coverage'] ?? null) === 'partial' || ($remote['coverage'] ?? null) === 'partial') {
                return $this->copy('partial_import', [[
                    'code' => 'DOCX_PARTIAL',
                    'location' => 'document',
                    'severity' => 'warning',
                    'action' => 'degraded',
                ]]);
            }
            $baseProj = $base['projection'] ?? 'original';
            if (
                (isset($local['projection']) && $local['projection'] !== $baseProj)
                || (isset($remote['projection']) && $remote['projection'] !== $baseProj)
            ) {
                return $this->conflict('projection_mismatch');
            }
            if (($local['signed'] ?? false) === true || ($remote['signed'] ?? false) === true) {
                return $this->copy('signed_package');
            }
        }

        $baseLayout = $base['layout'] ?? null;
        if (
            (array_key_exists('layout', $local) && $local['layout'] !== $baseLayout)
            || (array_key_exists('layout', $remote) && $remote['layout'] !== $baseLayout)
        ) {
            return $this->conflict('container_changed');
        }

        $bIdx = $this->indexBlocks($base['blocks'] ?? []);
        $lIdx = $this->indexBlocks($local['blocks'] ?? []);
        $rIdx = $this->indexBlocks($remote['blocks'] ?? []);

        if ($bIdx['duplicate'] || $lIdx['duplicate'] || $rIdx['duplicate']) {
            return $this->blocked('duplicate_id');
        }
        if ($bIdx['unmapped'] || $lIdx['unmapped'] || $rIdx['unmapped']) {
            return $this->copy('unmapped_identity');
        }

        $localChanged = !$this->blocksEqual($base['blocks'] ?? [], $local['blocks'] ?? []);
        if (!$localChanged || $this->blocksEqual($local['blocks'] ?? [], $remote['blocks'] ?? [])) {
            return [
                'decision' => 'noop',
                'reason' => 'already_current',
                'conflicts' => [],
                'losses' => [],
            ];
        }

        foreach ([$base, $local, $remote] as $snap) {
            foreach ($snap['blocks'] ?? [] as $block) {
                $text = (string) ($block['text'] ?? '');
                foreach ($block['marks'] ?? [] as $mark) {
                    if (!$this->isValidUtf16Range($text, $mark[0] ?? -1, $mark[1] ?? -1)) {
                        return $this->blocked('invalid_utf16');
                    }
                }
            }
        }

        $localReordered = $this->relativeOrderChanged($bIdx['order'], $lIdx['order']);
        $remoteReordered = $this->relativeOrderChanged($bIdx['order'], $rIdx['order']);
        if ($localReordered && $remoteReordered) {
            return $this->conflict('order_changed');
        }

        $localGaps = $this->gapInserts($bIdx['order'], $lIdx['order']);
        $remoteGaps = $this->gapInserts($bIdx['order'], $rIdx['order']);
        foreach (array_keys($localGaps) as $gap) {
            if (isset($remoteGaps[$gap])) {
                return $this->conflict('same_gap');
            }
        }

        $mergedMap = [];
        $localEditsByBlock = [];
        $deletedBlocks = [];

        $allIds = array_values(array_unique([...$bIdx['order'], ...$lIdx['order'], ...$rIdx['order']]));
        foreach ($allIds as $id) {
            $bb = $bIdx['map'][$id] ?? null;
            $lb = $lIdx['map'][$id] ?? null;
            $rb = $rIdx['map'][$id] ?? null;

            if ($bb === null) {
                $added = $lb ?? $rb;
                if ($added !== null) {
                    $mergedMap[$id] = $added;
                }

                continue;
            }
            if ($lb === null && $rb === null) {
                $deletedBlocks[$id] = true;

                continue;
            }
            if ($lb === null && $rb !== null) {
                if (($rb['text'] ?? '') !== ($bb['text'] ?? '') || !$this->marksEqual($rb['marks'] ?? [], $bb['marks'] ?? [])) {
                    return $this->conflict('delete_edit', $id);
                }
                $deletedBlocks[$id] = true;

                continue;
            }
            if ($lb !== null && $rb === null) {
                if (($lb['text'] ?? '') !== ($bb['text'] ?? '') || !$this->marksEqual($lb['marks'] ?? [], $bb['marks'] ?? [])) {
                    return $this->conflict('delete_edit', $id);
                }
                $deletedBlocks[$id] = true;

                continue;
            }

            $lDiff = $this->computeTextEdit((string) ($bb['text'] ?? ''), (string) ($lb['text'] ?? ''));
            $rDiff = $this->computeTextEdit((string) ($bb['text'] ?? ''), (string) ($rb['text'] ?? ''));

            if (($lDiff['ambiguous'] && $rDiff['changed']) || ($rDiff['ambiguous'] && $lDiff['changed'])) {
                return $this->conflict('ambiguous_alignment', $id);
            }

            $bMarks = $bb['marks'] ?? [];
            $lMarks = $lb['marks'] ?? [];
            $rMarks = $rb['marks'] ?? [];
            $lMarksChanged = !$this->marksEqual($bMarks, $lMarks);
            $rMarksChanged = !$this->marksEqual($bMarks, $rMarks);

            if ($lMarksChanged && $rDiff['edit'] !== null) {
                foreach ($lMarks as $m) {
                    if ($this->rangeOverlapsEdit((int) $m[0], (int) $m[1], $rDiff['edit'])) {
                        return $this->conflict('mark_text_overlap', $id);
                    }
                }
            }
            if ($rMarksChanged && $lDiff['edit'] !== null) {
                foreach ($rMarks as $m) {
                    if ($this->rangeOverlapsEdit((int) $m[0], (int) $m[1], $lDiff['edit'])) {
                        return $this->conflict('mark_text_overlap', $id);
                    }
                }
            }

            $mergedText = (string) ($bb['text'] ?? '');
            $blockLocalEdits = [];
            if ($lDiff['edit'] !== null && $rDiff['edit'] !== null) {
                $code = $this->editsConflict($lDiff['edit'], $rDiff['edit']);
                if ($code !== null) {
                    return $this->conflict($code, $id);
                }
                $mergedText = $this->applyTextEdits($mergedText, [$lDiff['edit'], $rDiff['edit']]);
                $blockLocalEdits[] = $lDiff['edit'];
            } elseif ($lDiff['edit'] !== null) {
                $mergedText = (string) ($lb['text'] ?? '');
                $blockLocalEdits[] = $lDiff['edit'];
            } elseif ($rDiff['edit'] !== null) {
                $mergedText = (string) ($rb['text'] ?? '');
            }

            if ($blockLocalEdits !== []) {
                $localEditsByBlock[$id] = $blockLocalEdits;
            }

            $out = ['id' => $id, 'text' => $mergedText];
            if ($lMarksChanged || $rMarksChanged || array_key_exists('marks', $bb)) {
                $out['marks'] = $this->mergeMarks($bMarks, $lMarks, $rMarks);
            }
            if (array_key_exists('breaks', $bb) || array_key_exists('breaks', $lb) || array_key_exists('breaks', $rb)) {
                $out['breaks'] = array_values($lb['breaks'] ?? $rb['breaks'] ?? $bb['breaks'] ?? []);
            }
            $mergedMap[$id] = $out;
        }

        $suggestionsOut = [];
        foreach ($remote['suggestions'] ?? [] as $sug) {
            [$sugId, $blockId, $start, $end] = $sug;
            $lEdits = $localEditsByBlock[$blockId] ?? [];
            foreach ($lEdits as $edit) {
                if ($this->rangeOverlapsEdit((int) $start, (int) $end, $edit)) {
                    return $this->conflict('review_overlap', (string) $blockId);
                }
            }
            if (isset($deletedBlocks[$blockId])) {
                return $this->conflict('review_overlap', (string) $blockId);
            }
            $suggestionsOut[] = [
                $sugId,
                $blockId,
                $this->shiftOffset((int) $start, $lEdits),
                $this->shiftOffset((int) $end, $lEdits),
            ];
        }

        $anchorsOut = [];
        $detached = [];
        foreach ($remote['anchors'] ?? [] as $anchor) {
            [$anchorId, $blockId, $start, $end] = $anchor;
            if (isset($deletedBlocks[$blockId])) {
                $detached[] = $anchorId;

                continue;
            }
            $lEdits = $localEditsByBlock[$blockId] ?? [];
            $anchorsOut[] = [
                $anchorId,
                $blockId,
                $this->shiftOffset((int) $start, $lEdits),
                $this->shiftOffset((int) $end, $lEdits),
            ];
        }

        $orderToUse = $localReordered ? $lIdx['order'] : ($remoteReordered ? $rIdx['order'] : $bIdx['order']);
        $finalBlocks = [];
        $count = count($orderToUse);
        for ($i = 0; $i < $count; $i++) {
            $id = $orderToUse[$i];
            if (!$localReordered && !$remoteReordered) {
                foreach ($localGaps[$i] ?? [] as $insId) {
                    if (isset($mergedMap[$insId])) {
                        $finalBlocks[] = $mergedMap[$insId];
                    }
                }
                foreach ($remoteGaps[$i] ?? [] as $insId) {
                    if (isset($mergedMap[$insId])) {
                        $finalBlocks[] = $mergedMap[$insId];
                    }
                }
            }
            if (isset($mergedMap[$id])) {
                $finalBlocks[] = $mergedMap[$id];
            }
        }
        if (!$localReordered && !$remoteReordered) {
            foreach ($localGaps[$count] ?? [] as $insId) {
                if (isset($mergedMap[$insId])) {
                    $finalBlocks[] = $mergedMap[$insId];
                }
            }
            foreach ($remoteGaps[$count] ?? [] as $insId) {
                if (isset($mergedMap[$insId])) {
                    $finalBlocks[] = $mergedMap[$insId];
                }
            }
        }

        $result = [
            'decision' => 'merge',
            'candidate' => ['blocks' => $finalBlocks],
            'conflicts' => [],
            'losses' => [],
        ];
        if ($isDocx) {
            $result['artifact'] = 'rebuild_copy';
        }
        if (array_key_exists('anchors', $remote)) {
            if ($anchorsOut !== []) {
                $result['anchors'] = $anchorsOut;
            }
            if ($detached !== []) {
                $result['detached'] = $detached;
            }
        }
        if (array_key_exists('suggestions', $remote) && $suggestionsOut !== []) {
            $result['suggestions'] = $suggestionsOut;
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private function conflict(string $code, ?string $blockId = null): array
    {
        $item = ['code' => $code];
        if ($blockId !== null) {
            $item['blockId'] = $blockId;
        }

        return [
            'decision' => 'conflict',
            'reason' => $code,
            'conflicts' => [$item],
            'losses' => [],
        ];
    }

    /**
     * @param  list<array<string, mixed>> $losses
     * @return array<string, mixed>
     */
    private function blocked(string $reason, array $losses = []): array
    {
        return ['decision' => 'blocked', 'reason' => $reason, 'conflicts' => [], 'losses' => $losses];
    }

    /**
     * @param  list<array<string, mixed>> $losses
     * @return array<string, mixed>
     */
    private function copy(string $reason, array $losses = []): array
    {
        return ['decision' => 'copy', 'reason' => $reason, 'conflicts' => [], 'losses' => $losses];
    }

    /**
     * @param  list<array<string, mixed>>                                                                            $blocks
     * @return array{map: array<string, array<string, mixed>>, order: list<string>, duplicate: bool, unmapped: bool}
     */
    private function indexBlocks(array $blocks): array
    {
        $map = [];
        $order = [];
        $duplicate = false;
        $unmapped = false;
        foreach ($blocks as $b) {
            $id = $b['id'] ?? null;
            if (!is_string($id) || $id === '') {
                $unmapped = true;

                continue;
            }
            if (isset($map[$id])) {
                $duplicate = true;

                continue;
            }
            $map[$id] = $b;
            $order[] = $id;
        }

        return ['map' => $map, 'order' => $order, 'duplicate' => $duplicate, 'unmapped' => $unmapped];
    }

    /**
     * @param list<array<string, mixed>> $a
     * @param list<array<string, mixed>> $b
     */
    private function blocksEqual(array $a, array $b): bool
    {
        if (count($a) !== count($b)) {
            return false;
        }
        foreach ($a as $i => $ba) {
            $bb = $b[$i] ?? null;
            if ($bb === null) {
                return false;
            }
            if (($ba['id'] ?? null) !== ($bb['id'] ?? null) || ($ba['text'] ?? '') !== ($bb['text'] ?? '')) {
                return false;
            }
            if (!$this->marksEqual($ba['marks'] ?? [], $bb['marks'] ?? [])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<array{0: int, 1: int, 2: string}> $a
     * @param list<array{0: int, 1: int, 2: string}> $b
     */
    private function marksEqual(array $a, array $b): bool
    {
        if (count($a) !== count($b)) {
            return false;
        }
        $sa = array_map(static fn (array $m): string => "{$m[0]}:{$m[1]}:{$m[2]}", $a);
        $sb = array_map(static fn (array $m): string => "{$m[0]}:{$m[1]}:{$m[2]}", $b);
        sort($sa);
        sort($sb);

        return $sa === $sb;
    }

    /**
     * @param  list<array{0: int, 1: int, 2: string}> $baseMarks
     * @param  list<array{0: int, 1: int, 2: string}> $localMarks
     * @param  list<array{0: int, 1: int, 2: string}> $remoteMarks
     * @return list<array{0: int, 1: int, 2: string}>
     */
    private function mergeMarks(array $baseMarks, array $localMarks, array $remoteMarks): array
    {
        $baseSet = [];
        foreach ($baseMarks as $m) {
            $baseSet["{$m[0]}:{$m[1]}:{$m[2]}"] = true;
        }
        $seen = [];
        $result = [];
        foreach ($localMarks as $m) {
            $k = "{$m[0]}:{$m[1]}:{$m[2]}";
            if (!isset($seen[$k])) {
                $seen[$k] = true;
                $result[] = [(int) $m[0], (int) $m[1], (string) $m[2]];
            }
        }
        foreach ($remoteMarks as $m) {
            $k = "{$m[0]}:{$m[1]}:{$m[2]}";
            if (!isset($baseSet[$k]) && !isset($seen[$k])) {
                $seen[$k] = true;
                $result[] = [(int) $m[0], (int) $m[1], (string) $m[2]];
            }
        }

        return $result;
    }

    /** @return list<int> */
    private function toUtf16Units(string $text): array
    {
        $utf16 = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
        $len = strlen($utf16);
        $units = [];
        for ($i = 0; $i < $len; $i += 2) {
            $units[] = ord($utf16[$i]) | (ord($utf16[$i + 1]) << 8);
        }

        return $units;
    }

    /** @param  list<int>  $units */
    private function fromUtf16Units(array $units): string
    {
        $bytes = '';
        foreach ($units as $u) {
            $bytes .= chr($u & 0xFF).chr(($u >> 8) & 0xFF);
        }

        return mb_convert_encoding($bytes, 'UTF-8', 'UTF-16LE');
    }

    private function isValidUtf16Range(string $text, mixed $start, mixed $end): bool
    {
        if (!is_int($start) || !is_int($end)) {
            return false;
        }
        $units = $this->toUtf16Units($text);
        $len = count($units);
        if ($start < 0 || $end < $start || $end > $len) {
            return false;
        }
        if ($this->isSurrogateSplit($units, $start) || $this->isSurrogateSplit($units, $end)) {
            return false;
        }

        return true;
    }

    /** @param  list<int>  $units */
    private function isSurrogateSplit(array $units, int $offset): bool
    {
        if ($offset <= 0 || $offset >= count($units)) {
            return false;
        }
        $prev = $units[$offset - 1];
        $curr = $units[$offset];

        return $prev >= 0xD800 && $prev <= 0xDBFF && $curr >= 0xDC00 && $curr <= 0xDFFF;
    }

    /** @return array{changed: bool, edit: array{start: int, end: int, inserted: list<int>}|null, ambiguous: bool} */
    private function computeTextEdit(string $base, string $target): array
    {
        if ($base === $target) {
            return ['changed' => false, 'edit' => null, 'ambiguous' => false];
        }
        $b = $this->toUtf16Units($base);
        $t = $this->toUtf16Units($target);
        $bLen = count($b);
        $tLen = count($t);

        $prefix = 0;
        $maxPrefix = min($bLen, $tLen);
        while ($prefix < $maxPrefix && $b[$prefix] === $t[$prefix]) {
            $prefix++;
        }

        $suffix = 0;
        $maxSuffix = min($bLen - $prefix, $tLen - $prefix);
        while ($suffix < $maxSuffix && $b[$bLen - 1 - $suffix] === $t[$tLen - 1 - $suffix]) {
            $suffix++;
        }

        $end = $bLen - $suffix;
        $inserted = array_slice($t, $prefix, $tLen - $suffix - $prefix);

        $ambiguous = false;
        if ($inserted === [] && $end > $prefix) {
            $firstDel = $b[$prefix];
            $lastDel = $b[$end - 1];
            if (($prefix > 0 && $b[$prefix - 1] === $firstDel) || ($end < $bLen && $b[$end] === $lastDel)) {
                $ambiguous = true;
            }
        }

        return [
            'changed' => true,
            'edit' => ['start' => $prefix, 'end' => $end, 'inserted' => $inserted],
            'ambiguous' => $ambiguous,
        ];
    }

    /** @param  list<array{start: int, end: int, inserted: list<int>}>  $edits */
    private function applyTextEdits(string $base, array $edits): string
    {
        usort($edits, static fn (array $a, array $b): int => $a['start'] <=> $b['start'] ?: $a['end'] <=> $b['end']);
        $b = $this->toUtf16Units($base);
        $out = [];
        $cursor = 0;
        foreach ($edits as $edit) {
            array_push($out, ...array_slice($b, $cursor, $edit['start'] - $cursor));
            array_push($out, ...$edit['inserted']);
            $cursor = $edit['end'];
        }
        array_push($out, ...array_slice($b, $cursor));

        return $this->fromUtf16Units($out);
    }

    /**
     * @param array{start: int, end: int, inserted: list<int>} $local
     * @param array{start: int, end: int, inserted: list<int>} $remote
     */
    private function editsConflict(array $local, array $remote): ?string
    {
        $li = $local['start'] === $local['end'];
        $ri = $remote['start'] === $remote['end'];
        if ($li && $ri) {
            return $local['start'] === $remote['start'] ? 'same_gap' : null;
        }
        if ($li || $ri) {
            $ins = $li ? $local : $remote;
            $span = $li ? $remote : $local;

            return ($ins['start'] >= $span['start'] && $ins['start'] <= $span['end']) ? 'boundary_insert' : null;
        }
        if ($local['start'] < $remote['end'] && $remote['start'] < $local['end']) {
            return 'text_overlap';
        }

        return null;
    }

    /** @param  array{start: int, end: int, inserted: list<int>}  $edit */
    private function rangeOverlapsEdit(int $start, int $end, array $edit): bool
    {
        if ($edit['start'] === $edit['end']) {
            return $edit['start'] > $start && $edit['start'] < $end;
        }

        return $edit['start'] < $end && $start < $edit['end'];
    }

    /** @param  list<array{start: int, end: int, inserted: list<int>}>  $edits */
    private function shiftOffset(int $offset, array $edits): int
    {
        $delta = 0;
        foreach ($edits as $edit) {
            if ($edit['end'] < $offset || ($edit['start'] === $edit['end'] && $edit['start'] < $offset)) {
                $delta += count($edit['inserted']) - ($edit['end'] - $edit['start']);
            }
        }

        return $offset + $delta;
    }

    /**
     * @param  list<string>             $baseOrder
     * @param  list<string>             $targetOrder
     * @return array<int, list<string>>
     */
    private function gapInserts(array $baseOrder, array $targetOrder): array
    {
        $basePos = array_flip($baseOrder);
        $gaps = [];
        $lastBaseIdx = -1;
        foreach ($targetOrder as $id) {
            if (isset($basePos[$id])) {
                $lastBaseIdx = $basePos[$id];
            } else {
                $gaps[$lastBaseIdx + 1][] = $id;
            }
        }

        return $gaps;
    }

    /**
     * @param list<string> $baseOrder
     * @param list<string> $targetOrder
     */
    private function relativeOrderChanged(array $baseOrder, array $targetOrder): bool
    {
        $baseSet = array_flip($baseOrder);
        $targetSet = array_flip($targetOrder);
        $bf = array_values(array_filter($baseOrder, static fn (string $id): bool => isset($targetSet[$id])));
        $tf = array_values(array_filter($targetOrder, static fn (string $id): bool => isset($baseSet[$id])));

        return $bf !== $tf;
    }
}
