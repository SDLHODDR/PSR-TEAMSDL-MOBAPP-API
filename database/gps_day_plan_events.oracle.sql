-- Apply to an existing GPS_LOCATION_EVENTS table that has the current refresh schema.
ALTER TABLE gps_location_events ADD CONSTRAINT gps_location_events_type_v2_ck CHECK (
    event_type IN (
        'login', 'manual_refresh', 'visit', 'scheduled', 'logout',
        'verification', 'pob_sob', 'field_work', 'non_field_work',
        'visit_start', 'visit_end', 'day_plan_view', 'day_plan_checklist'
    )
);
ALTER TABLE gps_location_events DROP CONSTRAINT gps_location_events_type_ck;
ALTER TABLE gps_location_events RENAME CONSTRAINT gps_location_events_type_v2_ck TO gps_location_events_type_ck;
