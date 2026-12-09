-- Версия сущности «Ласточки», последняя успешно применённая к проекции.
-- Нужна для отбрасывания запоздавших событий.

ALTER TABLE entity_map ADD COLUMN lastochka_version INTEGER NULL;
