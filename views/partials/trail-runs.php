<?php /** Release 7: club trail runs from the PaceMate partner API. @var array $tr result of PaceMateClient::trailRuns() */ ?>
<?php if ($tr['status'] === 'unavailable'): ?>
    <p class="muted" role="status">PaceMate is not answering right now, so club runs on this trail cannot be shown. The rest of this page is not affected.</p>
<?php elseif ($tr['runs'] === []): ?>
    <p class="muted">No running club has planned a run on this trail yet. Running clubs publish trail runs on PaceMate.</p>
<?php else: ?>
    <?php if ($tr['stale']): ?><p class="small muted" role="status"><?= e($tr['message']) ?></p><?php endif; ?>
    <p class="small muted">Running clubs on PaceMate run this trail. Join one to go with a group, or pick another day if you prefer a quiet trail.</p>
    <ul class="trail-runs">
        <?php foreach ($tr['runs'] as $run): $left = (int) $run['spots_left']; ?>
        <li class="trail-run">
            <div>
                <p class="title"><?= e($run['title']) ?></p>
                <p class="muted small"><?= e($run['club']) ?> · <?= e($run['date_label']) ?></p>
                <p class="small"><?= e(number_format((float) $run['distance_km'], 1)) ?> km<?= $run['pace'] !== '' ? ' · pace ' . e($run['pace']) . ' min/km' : '' ?><?= $run['level'] !== '' ? ' · ' . e(ucfirst($run['level'])) : '' ?>
                    · <span class="places<?= $left === 0 ? ' places-full' : '' ?>"><?= $left === 0 ? 'Full' : e($left) . ' place' . ($left === 1 ? '' : 's') . ' left' ?></span></p>
                <?php if ($run['meeting_point'] !== ''): ?><p class="muted small">Meet: <?= e($run['meeting_point']) ?></p><?php endif; ?>
            </div>
            <a class="btn btn-pacemate" href="<?= e($run['link']) ?>" target="_blank" rel="noopener"><span class="pm-mark" aria-hidden="true">P</span> View on PaceMate <span aria-hidden="true">↗</span><span class="sr-only">(opens PaceMate)</span></a>
        </li>
        <?php endforeach; ?>
    </ul>
    <p class="small muted">Data from PaceMate partner API · places can change at any time.</p>
<?php endif; ?>
