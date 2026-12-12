-- Release 7 (Assignment 3, integration with PaceMate): trail reports sent by partner apps through the API.
-- A partner report has no TrailSense user: it carries the reporter's display name and the partner's own id
-- (external_id), which makes POST /api/v1/trails/{id}/reports idempotent (same id twice = one report).
ALTER TABLE trail_report ALTER COLUMN user_id DROP NOT NULL;
ALTER TABLE trail_report ADD COLUMN source        VARCHAR(20)  NOT NULL DEFAULT 'trailsense';
ALTER TABLE trail_report ADD COLUMN external_id   VARCHAR(80);
ALTER TABLE trail_report ADD COLUMN reporter_name VARCHAR(100);
ALTER TABLE trail_report ADD CONSTRAINT ck_report_source CHECK (source IN ('trailsense', 'pacemate'));
-- TrailSense reports always have a user; partner reports always have an external id and a display name.
ALTER TABLE trail_report ADD CONSTRAINT ck_report_author CHECK (
    (source = 'trailsense' AND user_id IS NOT NULL)
    OR (source <> 'trailsense' AND external_id IS NOT NULL AND reporter_name IS NOT NULL));
CREATE UNIQUE INDEX uq_report_external ON trail_report (source, external_id) WHERE external_id IS NOT NULL;
