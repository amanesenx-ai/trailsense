<?php
declare(strict_types=1);

namespace TrailSense\Repositories;

use PDO;

/** F10 community trail condition reports. Release 7: reports from partner apps (PaceMate) too. */
final class TrailReportRepository
{
    public const CONDITIONS = [
        'good' => 'Good', 'muddy' => 'Muddy / slippery', 'obstacle' => 'Obstacle (fallen tree, rocks)',
        'overgrown' => 'Overgrown', 'closed' => 'Closed',
    ];

    /** Partner apps allowed to send reports (must match ck_report_source). */
    public const PARTNER_SOURCES = ['pacemate'];

    /** Author shown for a report: the TrailSense user, or the name the partner app sent. */
    private const AUTHOR = "COALESCE(u.name, r.reporter_name, 'Partner app')";

    public function __construct(private readonly PDO $db)
    {
    }

    public function create(int $trailId, int $userId, string $condition, string $note): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO trail_report (trail_id, user_id, condition, note) VALUES (?, ?, ?, ?) RETURNING id'
        );
        $stmt->execute([$trailId, $userId, $condition, $note]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Release 7: report sent by a partner app. Idempotent on (source, external_id):
     * the same external id twice returns the first report and does not insert again.
     * @return array{0: array, 1: bool} [report row, created now?]
     */
    public function createFromPartner(int $trailId, string $source, string $externalId, string $reporter,
        string $condition, string $note): array
    {
        $stmt = $this->db->prepare(
            'INSERT INTO trail_report (trail_id, user_id, condition, note, source, external_id, reporter_name)
             VALUES (?, NULL, ?, ?, ?, ?, ?)
             ON CONFLICT (source, external_id) WHERE external_id IS NOT NULL DO NOTHING
             RETURNING id'
        );
        $stmt->execute([$trailId, $condition, $note, $source, $externalId, $reporter]);
        $id = $stmt->fetchColumn();
        $row = $this->findByExternal($source, $externalId);
        return [$row, $id !== false];
    }

    public function findByExternal(string $source, string $externalId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, trail_id, condition, note, created_at, source, external_id, reporter_name
             FROM trail_report WHERE source = ? AND external_id = ?'
        );
        $stmt->execute([$source, $externalId]);
        return $stmt->fetch() ?: null;
    }

    /** AC10.2: most recent first, with author name and age in days. */
    public function recent(int $trailId, int $limit = 5): array
    {
        $stmt = $this->db->prepare(
            'SELECT r.id, r.condition, r.note, r.created_at, r.user_id, ' . self::AUTHOR . ' AS author, r.source,
                    (CURRENT_DATE - r.created_at::date) AS age_days
             FROM trail_report r LEFT JOIN app_user u ON u.id = r.user_id
             WHERE r.trail_id = ? ORDER BY r.created_at DESC, r.id DESC LIMIT ?'
        );
        $stmt->bindValue(1, $trailId, PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /** AC10.3: latest report of the last $days days, or null. Partner reports count too (release 7). */
    public function latestWithin(int $trailId, int $days = 14): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT r.condition, r.note, r.created_at, ' . self::AUTHOR . ' AS author, r.source,
                    (CURRENT_DATE - r.created_at::date) AS age_days
             FROM trail_report r LEFT JOIN app_user u ON u.id = r.user_id
             WHERE r.trail_id = ? AND r.created_at >= now() - make_interval(days => ?)
             ORDER BY r.created_at DESC, r.id DESC LIMIT 1'
        );
        $stmt->execute([$trailId, $days]);
        return $stmt->fetch() ?: null;
    }

    public function closedRecently(int $trailId, int $days = 14): bool
    {
        return ($this->latestWithin($trailId, $days)['condition'] ?? '') === 'closed';
    }
}
