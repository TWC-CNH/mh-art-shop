-- Platz der Begrenzung je IP (rate_limits.id), den dieser Bezahlvorgang belegt: wird beim Abbruch oder Ablauf
-- direkt zurückgegeben, auch wenn der Käufer inzwischen über einen anderen Anschluss kommt.

ALTER TABLE bestellungen
  ADD COLUMN begrenzung_id BIGINT UNSIGNED NULL AFTER bezahlt_am;
