"""Receives punches pushed by the eSSL/ZKTeco device and stores them for SAMS HRMS.

    python essl_server.py               run the receiver
    python essl_server.py --reprocess   rebuild daily attendance from attendance_logs

Settings come from environment variables; see essl-attendance.env.example.
"""
import argparse
import logging
import os
import sys
from datetime import datetime

import psycopg2
from flask import Flask, request
from waitress import serve

log = logging.getLogger("essl")
app = Flask(__name__)
app.config["MAX_CONTENT_LENGTH"] = 10 * 1024 * 1024


def required_env(name):
    value = os.environ.get(name, "").strip()
    if not value:
        sys.exit(f"Missing required setting: {name}")
    return value


ALLOWED_DEVICE_SNS = {
    sn.strip() for sn in required_env("ALLOWED_DEVICE_SNS").split(",") if sn.strip()
}
IGNORE_BEFORE = datetime.strptime(os.environ.get("IGNORE_BEFORE", "2026-05-01"), "%Y-%m-%d")
DB_CONFIG = {
    "host": os.environ.get("DB_HOST", "127.0.0.1"),
    "port": int(os.environ.get("DB_PORT", "5432")),
    "dbname": required_env("DB_DATABASE"),
    "user": required_env("DB_USERNAME"),
    "password": required_env("DB_PASSWORD"),
    "connect_timeout": 10,
}

# Earliest punch of the day is check-in, latest is check-out, whatever order
# they arrive in. Punches from unknown employees match no row and are left out.
# created_at/updated_at are UTC to match Laravel; punch times are device-local.
UPSERT_ATTENDANCE = """
    INSERT INTO processed_attendances AS p
        (user_id, employee_name, attendance_date, checkin_time, checkout_time,
         created_at, updated_at)
    SELECT e.user_id, e.employee_name, l.punch_time::date,
           MIN(l.punch_time::time), MAX(l.punch_time::time),
           now() AT TIME ZONE 'UTC', now() AT TIME ZONE 'UTC'
    FROM attendance_logs l
    JOIN employees e ON e.user_id = l.user_id
    WHERE {where}
    GROUP BY e.user_id, e.employee_name, l.punch_time::date
    ON CONFLICT (user_id, attendance_date) DO UPDATE
    SET checkin_time  = LEAST(p.checkin_time, EXCLUDED.checkin_time),
        checkout_time = GREATEST(p.checkout_time, EXCLUDED.checkout_time),
        updated_at    = EXCLUDED.updated_at
    WHERE p.checkin_time  IS DISTINCT FROM LEAST(p.checkin_time, EXCLUDED.checkin_time)
       OR p.checkout_time IS DISTINCT FROM GREATEST(p.checkout_time, EXCLUDED.checkout_time)
"""
UPSERT_ONE_DAY = UPSERT_ATTENDANCE.format(
    where="l.user_id = %s AND l.punch_time >= %s::date AND l.punch_time < %s::date + 1"
)
UPSERT_ALL = UPSERT_ATTENDANCE.format(where="l.punch_time >= %s")


def save_punch(conn, sn, row):
    """Store one punch and update that day's attendance in a single transaction."""
    parts = row.strip().split("\t")
    if len(parts) < 5:
        raise ValueError("expected at least 5 tab-separated fields")

    user_id, punch_text, status, verify = (part.strip() for part in parts[:4])
    punch_time = datetime.strptime(punch_text, "%Y-%m-%d %H:%M:%S")
    if punch_time < IGNORE_BEFORE:
        return

    with conn, conn.cursor() as cur:  # commits on success, rolls back on error
        cur.execute(
            """
            INSERT INTO attendance_logs
                (device_sn, user_id, punch_time, status, verify, raw_data,
                 created_at, updated_at)
            SELECT %s, %s, %s, %s, %s, %s,
                   now() AT TIME ZONE 'UTC', now() AT TIME ZONE 'UTC'
            WHERE NOT EXISTS (
                SELECT 1 FROM attendance_logs WHERE user_id = %s AND punch_time = %s
            )
            """,
            (sn, user_id, punch_time, status, verify, row, user_id, punch_time),
        )
        is_new = cur.rowcount == 1

        # Runs for duplicates too, so a resend repairs a day that was missed.
        cur.execute(UPSERT_ONE_DAY, (user_id, punch_time, punch_time))

        cur.execute("SELECT 1 FROM employees WHERE user_id = %s", (user_id,))
        if cur.fetchone() is None:
            log.warning("User %s is not in employees; raw punch kept, run --reprocess "
                        "after adding them", user_id)

    log.info("%s punch: user %s at %s", "Saved" if is_new else "Duplicate", user_id, punch_time)


@app.route("/iclock/cdata", methods=["GET", "POST"])
def iclock():
    sn = request.args.get("SN", "")
    if sn not in ALLOWED_DEVICE_SNS:
        log.warning("Rejected device SN=%r from %s", sn, request.remote_addr)
        return "Forbidden", 403

    if request.method == "GET":
        log.info("Device connected: %s", sn)
        return "OK"

    # Devices also push operation logs and user data here; only ATTLOG has punches.
    if request.args.get("table", "ATTLOG").upper() != "ATTLOG":
        return "OK"

    rows = request.get_data().decode("utf-8", errors="ignore").splitlines()
    conn = None
    try:
        conn = psycopg2.connect(**DB_CONFIG)
        for row in rows:
            if not row.strip():
                continue
            try:
                save_punch(conn, sn, row)
            except (ValueError, psycopg2.DataError) as exc:
                # Resending cannot fix a malformed row, so don't block the others.
                log.error("Skipped bad row %r: %s", row, exc)
    except psycopg2.Error:
        # Not "OK", so the device should send the batch again. Saved rows are
        # recognised as duplicates.
        log.exception("Database error; asking device %s to resend", sn)
        return "ERROR", 500
    finally:
        if conn is not None:
            conn.close()

    return "OK"


def reprocess():
    conn = psycopg2.connect(**DB_CONFIG)
    try:
        with conn, conn.cursor() as cur:
            cur.execute(UPSERT_ALL, (IGNORE_BEFORE,))
            log.info("Attendance days added or corrected: %d", cur.rowcount)
    finally:
        conn.close()


def main():
    logging.basicConfig(level=logging.INFO, format="%(levelname)s %(message)s")
    parser = argparse.ArgumentParser(description="SAMS HRMS biometric attendance receiver")
    parser.add_argument("--reprocess", action="store_true",
                        help="rebuild daily attendance from attendance_logs, then exit")
    if parser.parse_args().reprocess:
        reprocess()
        return

    # One worker thread: requests are handled in turn, so two copies of the same
    # punch cannot both pass the duplicate check.
    serve(app, host=os.environ.get("LISTEN_HOST", "0.0.0.0"),
          port=int(os.environ.get("LISTEN_PORT", "4370")), threads=1)


if __name__ == "__main__":
    main()
