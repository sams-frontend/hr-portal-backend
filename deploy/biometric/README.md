# Biometric attendance receiver

Receives punches from the eSSL/ZKTeco device at `/iclock/cdata` (port 4370) and
writes them to `attendance_logs` and `processed_attendances`.

Commands are for Ubuntu/Debian. Run them from this directory.

## 1. Check for an existing copy

```bash
sudo ss -tulpn | grep 4370
```

If one is running, note its service or cron entry. Leave it running until step 5.

## 2. Create a limited database user

Run `sudo -u postgres psql -d hr_portal` (use the database in Laravel's `.env`), then:

```sql
CREATE ROLE essl_receiver LOGIN;
\password essl_receiver
GRANT USAGE ON SCHEMA public TO essl_receiver;
GRANT SELECT ON employees TO essl_receiver;
GRANT SELECT, INSERT ON attendance_logs TO essl_receiver;
GRANT SELECT, INSERT, UPDATE ON processed_attendances TO essl_receiver;
GRANT USAGE ON SEQUENCE attendance_logs_id_seq, processed_attendances_id_seq TO essl_receiver;
```

## 3. Install

```bash
sudo apt install python3-venv
sudo useradd --system --shell /usr/sbin/nologin essl
sudo mkdir -p /opt/essl-attendance
sudo cp essl_server.py requirements.txt /opt/essl-attendance/
sudo python3 -m venv /opt/essl-attendance/venv
sudo /opt/essl-attendance/venv/bin/pip install -r /opt/essl-attendance/requirements.txt
sudo cp essl-attendance.service /etc/systemd/system/
sudo install -m 600 essl-attendance.env.example /etc/essl-attendance.env
sudo nano /etc/essl-attendance.env   # set DB_DATABASE, DB_PASSWORD, ALLOWED_DEVICE_SNS
```

## 4. Restrict the port to the device

```bash
sudo ufw allow from <DEVICE_IP> to any port 4370 proto tcp
sudo ufw status   # no other rule should allow 4370
```

If the device is at another site, use that office's public IP.

## 5. Switch over

Stop and disable the old copy, then:

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now essl-attendance
sudo systemctl status essl-attendance
sudo journalctl -u essl-attendance -f
```

Make a test punch. The log should show `Saved punch`. `Rejected device SN=...` means
that serial number is missing from `ALLOWED_DEVICE_SNS`.

## Update the script

Deploying Laravel does not update the receiver. After pulling a new version, run
from this directory:

```bash
sudo cp essl_server.py requirements.txt /opt/essl-attendance/
sudo /opt/essl-attendance/venv/bin/pip install -r /opt/essl-attendance/requirements.txt
sudo systemctl restart essl-attendance
sudo systemctl status essl-attendance
```

If `essl-attendance.service` changed, do this before the restart:

```bash
sudo cp essl-attendance.service /etc/systemd/system/
sudo systemctl daemon-reload
```

If `essl-attendance.env.example` has new settings, add them to
`/etc/essl-attendance.env` by hand. Do not copy over that file; it holds the password.

## Recover missed attendance

Run after the first install, and whenever an employee is added after they have
already punched. It is safe to repeat.

```bash
sudo bash -c 'set -a; . /etc/essl-attendance.env; exec runuser -u essl -- \
  /opt/essl-attendance/venv/bin/python /opt/essl-attendance/essl_server.py --reprocess'
```

It widens check-in/check-out to cover every raw punch, so a time corrected by hand
directly in the database can be changed back.

## Known limit

Attendance is grouped by calendar date, so a night shift that crosses midnight is
split over two days.
