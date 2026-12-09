-- Lease-lock для очереди: кто взял задачу и до какого времени.
ALTER TABLE jobs ADD COLUMN locked_by VARCHAR(100) NULL;
ALTER TABLE jobs ADD COLUMN locked_at VARCHAR(32) NULL;
ALTER TABLE jobs ADD COLUMN locked_until VARCHAR(32) NULL;
ALTER TABLE jobs ADD COLUMN heartbeat_at VARCHAR(32) NULL;
