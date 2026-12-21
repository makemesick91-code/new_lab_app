
BEGIN
  IF EXISTS (
    SELECT 1
    FROM pg_catalog.pg_shdepend AS d
    WHERE d.refclassid OPERATOR(pg_catalog.=) 'pg_catalog.pg_authid'::pg_catalog.regclass
      AND d.refobjid OPERATOR(pg_catalog.=) (
      SELECT r.oid FROM pg_catalog.pg_roles AS r
      WHERE r.rolname OPERATOR(pg_catalog.=) '{{ROLE}}'
    )
  ) THEN
    RAISE EXCEPTION 'r6c t2 guard: role still has shared dependencies';
  END IF;
  IF EXISTS (
    SELECT 1
    FROM pg_catalog.pg_auth_members AS m
    WHERE m.roleid OPERATOR(pg_catalog.=) (
            SELECT r.oid FROM pg_catalog.pg_roles AS r
            WHERE r.rolname OPERATOR(pg_catalog.=) '{{ROLE}}'
          )
       OR m.member OPERATOR(pg_catalog.=) (
            SELECT r.oid FROM pg_catalog.pg_roles AS r
            WHERE r.rolname OPERATOR(pg_catalog.=) '{{ROLE}}'
          )
       OR m.grantor OPERATOR(pg_catalog.=) (
            SELECT r.oid FROM pg_catalog.pg_roles AS r
            WHERE r.rolname OPERATOR(pg_catalog.=) '{{ROLE}}'
          )
  ) THEN
    RAISE EXCEPTION 'r6c t2 guard: role still named in pg_auth_members';
  END IF;
END
