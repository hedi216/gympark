#!/usr/bin/env python3
"""Copy the data of the former PostgreSQL database into a SQL file for MySQL/MariaDB.

The PostgreSQL database is only read. Connection settings are the usual libpq variables
(PGHOST, PGPORT, PGDATABASE, PGUSER, PGPASSWORD); "psql" must be on the PATH.

    pg_to_mysql.py /private/path/gympark-data.sql

Import the file into a database that has just been created by "php artisan migrate --force"
and BEFORE "php artisan gym:install", with phpMyAdmin or the mysql client. The file holds
personal data and password hashes: keep it private and delete it once imported.
"""
import json
import os
import subprocess
import sys
from decimal import Decimal

SKIP = {"__EFMigrationsHistory"}
# Filled with default rows by the Laravel migration; the PostgreSQL rows replace them.
SEEDED = ["PublicPrices", "PublicPricingSettings", "SpinPolicies"]
# Narrower in MySQL than in PostgreSQL (indexed column).
SHORTENED = {("SpinAudits", "EntityId"): 255}


def query(sql):
    environment = dict(os.environ, PGTZ="UTC", PGCLIENTENCODING="UTF8", PGDATESTYLE="ISO")
    done = subprocess.run(["psql", "-X", "-q", "-A", "-t", "-v", "ON_ERROR_STOP=1"], input=sql, env=environment,
                          capture_output=True, text=True, encoding="utf-8")
    if done.returncode:
        sys.exit(done.stderr)
    # One JSON document per line: JSON never contains a raw newline.
    return [json.loads(line, parse_float=Decimal) for line in done.stdout.split("\n") if line]


def text(value):
    return "_utf8mb4 X'" + value.encode("utf-8").hex() + "'" if value else "''"


def literal(value, kind):
    if value is None:
        return "NULL"
    if kind == "boolean":
        return "1" if value else "0"
    if kind in ("ARRAY", "json", "jsonb"):
        return text(json.dumps(value, ensure_ascii=False, separators=(",", ":"), default=float))
    if kind.startswith("timestamp"):
        if "infinity" in value:
            sys.exit(f"Unsupported instant: {value}")
        stamp = value.replace("T", " ")
        for suffix in ("+00:00", "+00", "Z"):
            stamp = stamp.removesuffix(suffix)
        return f"'{stamp}'"
    if isinstance(value, (int, Decimal)):
        return str(value)
    return text(value)


def main():
    if len(sys.argv) != 2:
        sys.exit(__doc__)
    columns = {}
    for row in query("SELECT row_to_json(c) FROM (SELECT table_name, column_name, data_type FROM information_schema.columns "
                     "WHERE table_schema = 'public' ORDER BY table_name, ordinal_position) c;"):
        if row["table_name"] not in SKIP:
            columns.setdefault(row["table_name"], []).append((row["column_name"], row["data_type"]))
    if "UserAccounts" not in columns:
        sys.exit("This does not look like the Gym Park database.")

    # A single repeatable-read transaction gives one consistent picture of all tables.
    script = "BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY;\n"
    for table in columns:
        script += f"SELECT json_build_object('table', '{table}', 'rows', coalesce(json_agg(t), '[]'::json))::jsonb FROM \"{table}\" t;\n"
    data = {entry["table"]: entry["rows"] for entry in query(script + "COMMIT;\n")}

    lines = ["SET NAMES utf8mb4;", "SET time_zone = '+00:00';", "SET FOREIGN_KEY_CHECKS = 0;", "START TRANSACTION;"]
    lines += [f"DELETE FROM `{table}`;" for table in SEEDED]
    for table, definition in columns.items():
        names = ",".join(f"`{name}`" for name, _ in definition)
        for row in data[table]:
            values = []
            for name, kind in definition:
                value = row[name]
                limit = SHORTENED.get((table, name))
                if limit and value and len(value) > limit:
                    value = value[:limit]
                    print(f"{table}.{name} shortened to {limit} characters (row {row.get('Id')})", file=sys.stderr)
                values.append(literal(value, kind))
            lines.append(f"INSERT INTO `{table}` ({names}) VALUES ({','.join(values)});")
    lines += ["COMMIT;", "SET FOREIGN_KEY_CHECKS = 1;"]
    # Compare these counts with the summary printed during the export.
    lines.append(" UNION ALL ".join(f"SELECT '{table}' AS `table`, COUNT(*) AS `rows` FROM `{table}`" for table in columns) + ";")

    descriptor = os.open(sys.argv[1], os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
    with os.fdopen(descriptor, "w", encoding="utf-8") as output:
        output.write("\n".join(lines) + "\n")
    for table in columns:
        print(f"{table}\t{len(data[table])}", file=sys.stderr)


if __name__ == "__main__":
    main()
