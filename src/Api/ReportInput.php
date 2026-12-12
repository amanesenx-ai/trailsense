<?php
declare(strict_types=1);

namespace TrailSense\Api;

use TrailSense\Repositories\TrailReportRepository;

/** Release 7: validation of a partner trail report (pure, unit-tested). */
final class ReportInput
{
    /**
     * @return array{condition:string,note:string,reporter_name:string,external_id:string}
     * @throws ApiError 422 with one message per invalid field
     */
    public static function validate(array $in): array
    {
        $errors = [];
        $condition = is_string($in['condition'] ?? null) ? $in['condition'] : '';
        if (!array_key_exists($condition, TrailReportRepository::CONDITIONS)) {
            $errors['condition'] = 'condition must be one of: ' . implode(', ', array_keys(TrailReportRepository::CONDITIONS)) . '.';
        }
        $note = is_string($in['note'] ?? null) ? trim($in['note']) : '';
        if (isset($in['note']) && !is_string($in['note'])) {
            $errors['note'] = 'note must be text.';
        } elseif (mb_strlen($note) > 300) {
            $errors['note'] = 'note can have at most 300 characters.';
        }
        $reporter = is_string($in['reporter_name'] ?? null) ? trim($in['reporter_name']) : '';
        if ($reporter === '' || mb_strlen($reporter) > 100) {
            $errors['reporter_name'] = 'reporter_name is required (1–100 characters).';
        }
        $external = is_string($in['external_id'] ?? null) ? trim($in['external_id']) : '';
        if (preg_match('/^[A-Za-z0-9._:-]{1,80}$/', $external) !== 1) {
            $errors['external_id'] = 'external_id is required: 1–80 letters, digits or . _ : -';
        }
        if ($errors !== []) {
            throw new ApiError(422, 'The report has invalid fields.', $errors);
        }
        return ['condition' => $condition, 'note' => $note, 'reporter_name' => $reporter, 'external_id' => $external];
    }
}
