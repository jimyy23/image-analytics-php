-- Run after schema.sql, with HTTP traffic stopped and a database backup.
-- The original image_requests table is retained for verification and rollback.
SET NAMES utf8mb4;
START TRANSACTION;

CREATE TEMPORARY TABLE legacy_visits ENGINE=InnoDB AS
SELECT id, image_id, requested_at, BINARY source AS source, user_agent, referrer,
       CASE WHEN IS_IPV4_MAPPED(INET6_ATON(ip)) THEN RIGHT(INET6_ATON(ip), 4)
            ELSE INET6_ATON(ip) END AS packed_ip
FROM image_requests
WHERE IS_IPV4(ip) OR IS_IPV6(ip);

INSERT INTO visitors (ip)
SELECT DISTINCT packed_ip FROM legacy_visits
ON DUPLICATE KEY UPDATE visitors.ip = visitors.ip;

INSERT INTO visitor_images (image_id, visitor_id, source, first_seen, last_seen, user_agent, referrer)
SELECT image_id, visitor_id, source, first_seen, seen_at, agent, refer
FROM (
    SELECT l.image_id, v.id AS visitor_id, l.source,
           MIN(l.requested_at) OVER (PARTITION BY l.image_id, v.id, l.source) AS first_seen,
           l.requested_at AS seen_at, l.user_agent AS agent, l.referrer AS refer,
           ROW_NUMBER() OVER (PARTITION BY l.image_id, v.id, l.source ORDER BY l.requested_at DESC, l.id DESC) AS rank_number
    FROM legacy_visits l JOIN visitors v ON v.ip = l.packed_ip
) ranked
WHERE rank_number = 1
ON DUPLICATE KEY UPDATE
    first_seen = LEAST(visitor_images.first_seen, ranked.first_seen),
    user_agent = IF(ranked.seen_at > visitor_images.last_seen, ranked.agent, visitor_images.user_agent),
    referrer = IF(ranked.seen_at > visitor_images.last_seen, ranked.refer, visitor_images.referrer),
    last_seen = GREATEST(visitor_images.last_seen, ranked.seen_at);

DROP TEMPORARY TABLE legacy_visits;
COMMIT;
