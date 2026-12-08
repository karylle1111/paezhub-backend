ALTER TABLE paez_hub.assessment_attempts
    ADD COLUMN question_order JSON NULL,
    ADD COLUMN choice_orders JSON NULL;