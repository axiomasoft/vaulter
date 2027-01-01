<?php

declare(strict_types=1);

namespace Vaulter\Documents\Merge;

use Packman\Attributes\Api;

/**
 * @phpstan-type Block array{id?: mixed, text?: string, marks?: list<array{int,int,string}>, breaks?: list<mixed>, ...}
 * @phpstan-type Anchor array{string,string,int,int}
 *
 * Pure three-way merge for structured block documents (PHP counterpart of `@vaulter/vue` threeWay.ts).
 * Operates strictly in UTF-16 code unit coordinates to match TipTap / ProseMirror / JS.
 */
#[Api(since: '1.0')]
final class ThreeWayDocument
{
    /**
     * @param  array<string, mixed>|null                                      $base
     * @param  array<string, mixed>                                           $local
     * @param  array<string, mixed>                                           $remote
     * @return array{decision: string, candidate?: array<string, mixed>, ...}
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
        if (isset($remote['schemaVersion']) && (!is_int($remote['schemaVersion']) || $remote['schemaVersion'] > 2)) {
            return $this->copy('unsupported_schema');
        }
        if ($base === null) {
            return $this->copy('base_unavailable');
        }
        if (isset($remote['generation']) && (!is_int($remote['generation']) || $remote['generation'] !== ($base['generation'] ?? 1))) {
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

        $baseBlocks = $base['blocks'] ?? [];
        $localBlocks = $local['blocks'] ?? [];
        $remoteBlocks = $remote['blocks'] ?? [];
        $anchors = $remote['anchors'] ?? [];
        $suggestions = $remote['suggestions'] ?? [];
        if (!$this->validBlocks($baseBlocks) || !$this->validBlocks($localBlocks) || !$this->validBlocks($remoteBlocks)
            || !$this->validRanges($anchors) || !$this->validRanges($suggestions)) {
            return $this->blocked('invalid_snapshot');
        }

        $bIdx = $this->indexBlocks($baseBlocks);
        $lIdx = $this->indexBlocks($localBlocks);
        $rIdx = $this->indexBlocks($remoteBlocks);

        if ($bIdx['duplicate'] || $lIdx['duplicate'] || $rIdx['duplicate']) {
            return $this->blocked('duplicate_id');
        }
        if ($bIdx['unmapped'] || $lIdx['unmapped'] || $rIdx['unmapped']) {
            return $this->copy('unmapped_identity');
        }

        $localChanged = !$this->blocksEqual($baseBlocks, $localBlocks);
        if (!$localChanged || $this->blocksEqual($localBlocks, $remoteBlocks)) {
            return [
                'decision' => 'noop',
                'reason' => 'already_current',
                'conflicts' => [],
                'losses' => [],
            ];
        }

        foreach ([$baseBlocks, $localBlocks, $remoteBlocks] as $blocks) {
            foreach ($blocks as $block) {
                $text = $block['text'] ?? '';
                foreach ($block['marks'] ?? [] as $mark) {
                    if (!$this->isValidUtf16Range($text, $mark[0], $mark[1])) {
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
            if ($lb === null) {
                if (($rb['text'] ?? '') !== ($bb['text'] ?? '') || !$this->marksEqual($rb['marks'] ?? [], $bb['marks'] ?? [])) {
                    return $this->conflict('delete_edit', $id);
                }
                $deletedBlocks[$id] = true;

                continue;
            }
            if ($rb === null) {
                if (($lb['text'] ?? '') !== ($bb['text'] ?? '') || !$this->marksEqual($lb['marks'] ?? [], $bb['marks'] ?? [])) {
                    return $this->conflict('delete_edit', $id);
                }
                $deletedBlocks[$id] = true;

                continue;
            }

            $lDiff = $this->computeTextEdit($bb['text'] ?? '', $lb['text'] ?? '');
            $rDiff = $this->computeTextEdit($bb['text'] ?? '', $rb['text'] ?? '');

            if (($lDiff['ambiguous'] && $rDiff['changed']) || ($rDiff['ambiguous'] && $lDiff['changed'])) {
                return $this->conflict('ambiguous_alignment', $id);
            }

            $bMarks = $bb['marks'] ?? [];
            $lMarks = $lb['marks'] ?? [];
            $rMarks = $rb['marks'] ?? [];
            $lMarksChanged = !$this->marksEqual($bMarks, $lMarks);
            $rMarksChanged = !$this->marksEqual($bMarks, $rMarks);

            $mergedText = $bb['text'] ?? '';
            $blockLocalEdits = [];
            if ($lDiff['edit'] !== null && $rDiff['edit'] !== null) {
                $code = $this->editsConflict($lDiff['edit'], $rDiff['edit']);
                if ($code !== null) {
                    return $this->conflict($code, $id);
                }
                $mergedText = $this->applyTextEdits($mergedText, [$lDiff['edit'], $rDiff['edit']]);
                $blockLocalEdits[] = $lDiff['edit'];
            } elseif ($lDiff['edit'] !== null) {
                $mergedText = $lb['text'] ?? '';
                $blockLocalEdits[] = $lDiff['edit'];
            } elseif ($rDiff['edit'] !== null) {
                $mergedText = $rb['text'] ?? '';
            }

            if ($blockLocalEdits !== []) {
                $localEditsByBlock[$id] = $blockLocalEdits;
            }

            $out = ['id' => $id, 'text' => $mergedText];
            if ($lMarksChanged || $rMarksChanged || array_key_exists('marks', $bb)) {
                $remoteInLocal = $this->editAfter($rDiff['edit'], $lDiff['edit']);
                $localInRemote = $this->editAfter($lDiff['edit'], $rDiff['edit']);
                $localMarks = $this->shiftMarks($lMarks, $remoteInLocal, $lMarksChanged);
                $remoteMarks = $this->shiftMarks($rMarks, $localInRemote, $rMarksChanged);
                if ($localMarks === null || $remoteMarks === null) {
                    return $this->conflict('mark_text_overlap', $id);
                }

                $baseMarks = $this->shiftMarks($bMarks, $lDiff['edit']);
                $out['marks'] = $this->mergeMarks(
                    $this->shiftMarks($baseMarks, $remoteInLocal),
                    $localMarks,
                    $remoteMarks,
                );
            }
            if (array_key_exists('breaks', $bb) || array_key_exists('breaks', $lb) || array_key_exists('breaks', $rb)) {
                $out['breaks'] = $lb['breaks'] ?? $rb['breaks'] ?? $bb['breaks'] ?? [];
            }
            $mergedMap[$id] = $out;
        }

        foreach ($allIds as $id) {
            $block = $mergedMap[$id] ?? null;
            foreach ($block['marks'] ?? [] as [$start, $end]) {
                if ($start >= $end || !$this->isValidUtf16Range($block['text'] ?? '', $start, $end)) {
                    return $this->conflict('mark_text_overlap', $id);
                }
            }
        }

        $suggestionsOut = [];
        foreach ($suggestions as $sug) {
            [$sugId, $blockId, $start, $end] = $sug;
            $lEdits = $localEditsByBlock[$blockId] ?? [];
            foreach ($lEdits as $edit) {
                if ($this->rangeOverlapsEdit($start, $end, $edit)) {
                    return $this->conflict('review_overlap', $blockId);
                }
            }
            if (isset($deletedBlocks[$blockId])) {
                return $this->conflict('review_overlap', $blockId);
            }
            $suggestionsOut[] = [
                $sugId,
                $blockId,
                $this->shiftOffset($start, $lEdits),
                $this->shiftOffset($end, $lEdits),
            ];
        }

        $anchorsOut = [];
        $detached = [];
        foreach ($anchors as $anchor) {
            [$anchorId, $blockId, $start, $end] = $anchor;
            if (isset($deletedBlocks[$blockId])) {
                $detached[] = $anchorId;

                continue;
            }
            $lEdits = $localEditsByBlock[$blockId] ?? [];
            $anchorsOut[] = [
                $anchorId,
                $blockId,
                $this->shiftOffset($start, $lEdits),
                $this->shiftOffset($end, $lEdits),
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

    /** @return array{decision: 'conflict', reason: string, conflicts: list<array<string, mixed>>, losses: list<array<string, mixed>>} */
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
     * @param  list<array<string, mixed>>                                                                                            $losses
     * @return array{decision: 'blocked', reason: string, conflicts: list<array<string, mixed>>, losses: list<array<string, mixed>>}
     */
    private function blocked(string $reason, array $losses = []): array
    {
        return ['decision' => 'blocked', 'reason' => $reason, 'conflicts' => [], 'losses' => $losses];
    }

    /**
     * @param  list<array<string, mixed>>                                                                                         $losses
     * @return array{decision: 'copy', reason: string, conflicts: list<array<string, mixed>>, losses: list<array<string, mixed>>}
     */
    private function copy(string $reason, array $losses = []): array
    {
        return ['decision' => 'copy', 'reason' => $reason, 'conflicts' => [], 'losses' => $losses];
    }

    /** @phpstan-assert-if-true list<Block> $blocks */
    private function validBlocks(mixed $blocks): bool
    {
        if (!is_array($blocks) || !array_is_list($blocks)) {
            return false;
        }
        foreach ($blocks as $block) {
            if (!is_array($block) || !is_string($block['text'] ?? '')) {
                return false;
            }
            $breaks = $block['breaks'] ?? [];
            $marks = $block['marks'] ?? [];
            if (!is_array($breaks) || !array_is_list($breaks) || !is_array($marks) || !array_is_list($marks)) {
                return false;
            }
            foreach ($marks as $mark) {
                if (!is_array($mark) || !array_is_list($mark) || count($mark) !== 3
                    || !is_int($mark[0]) || !is_int($mark[1]) || !is_string($mark[2])) {
                    return false;
                }
            }
        }

        return true;
    }

    /** @phpstan-assert-if-true list<Anchor> $ranges */
    private function validRanges(mixed $ranges): bool
    {
        if (!is_array($ranges) || !array_is_list($ranges)) {
            return false;
        }

        return array_all($ranges, static fn (mixed $range): bool => is_array($range)
            && array_is_list($range) && count($range) === 4
            && is_string($range[0]) && is_string($range[1]) && is_int($range[2]) && is_int($range[3])
            && $range[2] >= 0 && $range[3] >= $range[2]);
    }

    /**
     * @param  list<Block>                                                                            $blocks
     * @return array{map: array<string, Block>, order: list<string>, duplicate: bool, unmapped: bool}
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
     * @param list<Block> $a
     * @param list<Block> $b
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

    /** @param array{int, int, string} $mark */
    private function markKey(array $mark): string
    {
        return "{$mark[0]}:{$mark[1]}:{$mark[2]}";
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
        $sa = array_map($this->markKey(...), $a);
        $sb = array_map($this->markKey(...), $b);
        sort($sa);
        sort($sb);

        return $sa === $sb;
    }

    /**
     * Express a disjoint base edit in the other snapshot's coordinates.
     *
     * @param  array{start: int, end: int, inserted: list<int>}|null $edit
     * @param  array{start: int, end: int, inserted: list<int>}|null $other
     * @return array{start: int, end: int, inserted: list<int>}|null
     */
    private function editAfter(?array $edit, ?array $other): ?array
    {
        if ($edit !== null && $other !== null && $other['end'] <= $edit['start']) {
            $delta = count($other['inserted']) - ($other['end'] - $other['start']);
            $edit['start'] += $delta;
            $edit['end'] += $delta;
        }

        return $edit;
    }

    /**
     * @param  list<array{0: int, 1: int, 2: string}>                                                        $marks
     * @param  array{start: int, end: int, inserted: list<int>}|null                                         $edit
     * @return ($rejectOverlap is true ? list<array{int, int, string}>|null : list<array{int, int, string}>)
     */
    private function shiftMarks(array $marks, ?array $edit, bool $rejectOverlap = false): ?array
    {
        if ($edit === null) {
            return $marks;
        }
        $result = [];
        foreach ($marks as [$start, $end, $type]) {
            if ($rejectOverlap && $this->rangeOverlapsEdit($start, $end, $edit)) {
                return null;
            }
            // Keep insertions at either boundary outside the marked text.
            $result[] = [
                $this->shiftOffset($start, [$edit], true),
                $this->shiftOffset($end, [$edit], $edit['start'] !== $edit['end']),
                $type,
            ];
        }

        return $result;
    }

    /**
     * @param  list<array{0: int, 1: int, 2: string}> $baseMarks
     * @param  list<array{0: int, 1: int, 2: string}> $localMarks
     * @param  list<array{0: int, 1: int, 2: string}> $remoteMarks
     * @return list<array{0: int, 1: int, 2: string}>
     */
    private function mergeMarks(array $baseMarks, array $localMarks, array $remoteMarks): array
    {
        $baseSet = array_fill_keys(array_map($this->markKey(...), $baseMarks), true);
        $remoteSet = array_fill_keys(array_map($this->markKey(...), $remoteMarks), true);
        $result = [];
        foreach ($localMarks as $mark) {
            $k = $this->markKey($mark);
            if (!isset($baseSet[$k]) || isset($remoteSet[$k])) {
                $result[$k] = $mark;
            }
        }
        foreach ($remoteMarks as $mark) {
            $k = $this->markKey($mark);
            if (!isset($baseSet[$k])) {
                $result[$k] = $mark;
            }
        }

        return array_values($result);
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

        return !$this->isSurrogateSplit($units, $start) && !$this->isSurrogateSplit($units, $end);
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
        usort($edits, static fn (array $a, array $b): int => [$a['start'], $a['end']] <=> [$b['start'], $b['end']]);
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
    private function shiftOffset(int $offset, array $edits, bool $includeEqual = false): int
    {
        $delta = 0;
        foreach ($edits as $edit) {
            if ($edit['end'] < $offset || ($includeEqual && $edit['end'] === $offset)) {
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
