ALTER TABLE paez_hub.assessment_exemption_tokens
    ADD COLUMN token_code CHAR(32)
    CHARACTER SET ascii COLLATE ascii_bin NULL
    AFTER token_hash;