
DECLARE
  v_timezone text;
  v_datestyle text;
  v_intervalstyle text;
  v_extra_float_digits text;
  v_bytea_output text;
  v_quote_all_identifiers text;
  v_standard_conforming_strings text;
  v_digest text;
BEGIN
  v_timezone := pg_catalog.current_setting('TimeZone');
  v_datestyle := pg_catalog.current_setting('DateStyle');
  v_intervalstyle := pg_catalog.current_setting('IntervalStyle');
  v_extra_float_digits := pg_catalog.current_setting('extra_float_digits');
  v_bytea_output := pg_catalog.current_setting('bytea_output');
  v_quote_all_identifiers := pg_catalog.current_setting('quote_all_identifiers');
  v_standard_conforming_strings := pg_catalog.current_setting('standard_conforming_strings');
  PERFORM pg_catalog.set_config('TimeZone', 'UTC', true);
  PERFORM pg_catalog.set_config('DateStyle', 'ISO, YMD', true);
  PERFORM pg_catalog.set_config('IntervalStyle', 'postgres', true);
  PERFORM pg_catalog.set_config('extra_float_digits', '1', true);
  PERFORM pg_catalog.set_config('bytea_output', 'hex', true);
  PERFORM pg_catalog.set_config('quote_all_identifiers', 'off', true);
  PERFORM pg_catalog.set_config('standard_conforming_strings', 'on', true);
  SELECT q.digest INTO v_digest FROM (
{{HASH_QUERY}}
  ) AS q;
  PERFORM pg_catalog.set_config('TimeZone', v_timezone, true);
  PERFORM pg_catalog.set_config('DateStyle', v_datestyle, true);
  PERFORM pg_catalog.set_config('IntervalStyle', v_intervalstyle, true);
  PERFORM pg_catalog.set_config('extra_float_digits', v_extra_float_digits, true);
  PERFORM pg_catalog.set_config('bytea_output', v_bytea_output, true);
  PERFORM pg_catalog.set_config('quote_all_identifiers', v_quote_all_identifiers, true);
  PERFORM pg_catalog.set_config('standard_conforming_strings', v_standard_conforming_strings, true);
  IF pg_catalog.current_setting('TimeZone') IS DISTINCT FROM v_timezone
     OR pg_catalog.current_setting('DateStyle') IS DISTINCT FROM v_datestyle
     OR pg_catalog.current_setting('IntervalStyle') IS DISTINCT FROM v_intervalstyle
     OR pg_catalog.current_setting('extra_float_digits') IS DISTINCT FROM v_extra_float_digits
     OR pg_catalog.current_setting('bytea_output') IS DISTINCT FROM v_bytea_output
     OR pg_catalog.current_setting('quote_all_identifiers') IS DISTINCT FROM v_quote_all_identifiers
     OR pg_catalog.current_setting('standard_conforming_strings') IS DISTINCT FROM v_standard_conforming_strings THEN
    RAISE EXCEPTION 'r6c d-cat assertion restore failed';
  END IF;
  IF v_digest IS DISTINCT FROM '{{EXPECTED_HASH}}' THEN
    RAISE EXCEPTION 'r6c d-cat postcondition failed';
  END IF;
END
