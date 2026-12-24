CREATE TABLE medical_condition_translations (
    condition_id bigint NOT NULL REFERENCES medical_conditions(id), locale_code varchar(20) NOT NULL REFERENCES locales(code),
    display_name varchar(160) NOT NULL CHECK(display_name <> '' AND display_name=btrim(display_name,E' \t\r\n\013\f'||chr(160))),
    description text CHECK(length(description) BETWEEN 1 AND 5000), deleted_at timestamptz,
    PRIMARY KEY (condition_id,locale_code)
);
CREATE INDEX medical_condition_translations_locale_index ON medical_condition_translations(locale_code);

CREATE FUNCTION guard_medical_condition_translations() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP IN ('DELETE','TRUNCATE') THEN RAISE EXCEPTION 'Retain medical_condition_translations'; END IF;
    IF TG_OP='UPDATE' AND (
        OLD.condition_id <> NEW.condition_id OR OLD.locale_code <> NEW.locale_code
    ) THEN RAISE EXCEPTION 'Invalid medical_condition_translations change'; END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER guard_medical_condition_translations BEFORE UPDATE OR DELETE ON medical_condition_translations
    FOR EACH ROW EXECUTE FUNCTION guard_medical_condition_translations();
CREATE TRIGGER retain_medical_condition_translations BEFORE TRUNCATE ON medical_condition_translations
    FOR EACH STATEMENT EXECUTE FUNCTION guard_medical_condition_translations();
