<?php

declare(strict_types=1);

/*
 * Pack 68s5 — the A27 domain-reduction predicate (OD-R6-2 v15 row A27 and §4.2 item 17; review 68q R14-L2).
 * It reduces a line of R6-B3c's RuntimePrivilegeSurface::enumerate() (format kind|identity|privilege|via|grantable) to
 * A27's domain, the domain the 68g1 pack's `scoped` CTE produces: the baseline document's kinds (no layout kind, no
 * `public` or extension schema line, RuntimePrivilegeSurface::baselineDocument), no line held by the session user
 * itself (A27's grantees are PUBLIC and the two monitoring roles with their memberships), schema lines only for
 * pg_catalog and information_schema, every language, parameter and tablespace line, and any other line only for an
 * object of pg_catalog, information_schema or an allowlisted extension. It is committed with the pack; its sha256 is
 * recorded in the A27 record. A C-e fix never changes it (v15 row A27).
 */
function a27_in_domain(string $line): bool
{
    $f = explode('|', $line);
    if (count($f) !== 5) {
        return false;
    }
    [$kind, $identity, , $via] = $f;
    $layout = ['database', 'default privilege', 'membership', 'object in another database', 'ownership', 'role attribute', 'role setting'];
    if (in_array($kind, $layout, true) || $via === 'RUNTIME') {
        return false;
    }
    if ($kind === 'schema') {
        return in_array($identity, ['pg_catalog', 'information_schema'], true);
    }
    if (in_array($kind, ['language', 'parameter', 'tablespace'], true)) {
        return true;
    }
    foreach (['pg_catalog.', 'information_schema.', 'extension:pg_stat_statements.', 'extension:plpgsql.'] as $prefix) {
        if (str_starts_with($identity, $prefix)) {
            return true;
        }
    }

    return false;
}
