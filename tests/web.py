"""Exercise the LabLink UI over HTTP using disposable XAMPP services."""

import argparse
from contextlib import contextmanager
from http.cookiejar import CookieJar
from html.parser import HTMLParser
from pathlib import Path
import os
import secrets
import socket
import subprocess
import tempfile
import time
from urllib.error import HTTPError, URLError
from urllib.parse import urlencode
from urllib.request import HTTPRedirectHandler, HTTPCookieProcessor, build_opener, urlopen

from mariadb_instance import HIDDEN, PHP, PROJECT, XAMPP, isolated_instance


@contextmanager
def apache(db, public=PROJECT / 'public', prefix=''):
    apache_root = (XAMPP / 'apache').as_posix()
    php_root = (XAMPP / 'php').as_posix()
    with tempfile.TemporaryDirectory(prefix='lablink-apache-') as temporary:
        scratch = Path(temporary).resolve()
        with socket.socket() as listener:
            listener.bind(('127.0.0.1', 0))
            port = listener.getsockname()[1]
        base_url = f'http://127.0.0.1:{port}{prefix}/'
        config = scratch / 'httpd.conf'
        alias = ''
        if prefix:
            alias = f'LoadModule alias_module modules/mod_alias.so\nAlias "{prefix}/" "{public.as_posix()}/"'
        (scratch / 'php.ini').write_text(f'''extension_dir="{php_root}/ext"
extension=pdo_mysql
extension=mbstring
display_errors=Off
log_errors=On
''', encoding='utf-8')
        config.write_text(f'''
ServerRoot "{apache_root}"
ServerName 127.0.0.1
Listen 127.0.0.1:{port}
PidFile "{scratch.as_posix()}/httpd.pid"
ErrorLog "{scratch.as_posix()}/error.log"
LoadModule authz_core_module modules/mod_authz_core.so
LoadModule dir_module modules/mod_dir.so
LoadModule mime_module modules/mod_mime.so
LoadFile "{php_root}/php8ts.dll"
LoadModule php_module "{php_root}/php8apache2_4.dll"
PHPIniDir "{scratch.as_posix()}"
TypesConfig conf/mime.types
DirectoryIndex index.php
DocumentRoot "{(scratch if prefix else public).as_posix()}"
{alias}
<Directory "{public.as_posix()}">
    Require all granted
    Options -Indexes
    AddHandler application/x-httpd-php .php
    php_value session.save_path "{scratch.as_posix()}"
</Directory>
''', encoding='utf-8')
        env = {**os.environ, **{key.replace('_TEST', ''): value for key, value in db.php_env.items()
                                if key.startswith('LABLINK_TEST_')}}
        out = scratch / 'startup.log'
        with out.open('wb') as log:
            server = subprocess.Popen([XAMPP / 'apache/bin/httpd.exe', '-f', config], env=env, cwd=scratch,
                                      stdout=log, stderr=log, creationflags=HIDDEN)
            try:
                for _ in range(150):
                    if server.poll() is not None:
                        raise RuntimeError(out.read_text(encoding='utf-8', errors='replace'))
                    try:
                        with urlopen(base_url, timeout=1):
                            pass
                        break
                    except HTTPError:
                        break
                    except URLError:
                        time.sleep(.1)
                else:
                    raise RuntimeError('Apache did not start on the test port.')
                yield base_url
            except (AssertionError, RuntimeError):
                log_path = scratch / 'error.log'
                if log_path.exists():
                    detail = log_path.read_text(encoding='utf-8', errors='replace')
                    for secret in (db.php_env['LABLINK_TEST_PASSWORD'], db.client_env['MYSQL_PWD']):
                        detail = detail.replace(secret, '[redacted]')
                    print('\n'.join(detail.splitlines()[-12:]), flush=True)
                raise
            finally:
                subprocess.run(['taskkill', '/PID', str(server.pid), '/T', '/F'], capture_output=True,
                               timeout=10, creationflags=HIDDEN)
                server.wait(timeout=10)


class FormFields(HTMLParser):
    def __init__(self, html):
        super().__init__()
        self.inputs = {}
        self.feed(html)

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag == 'input' and attrs.get('name'):
            self.inputs.setdefault(attrs['name'], attrs.get('value', ''))


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


class Client:
    def __init__(self, url):
        self.url = url
        self.cookies = CookieJar()
        self.opener = build_opener(NoRedirect(), HTTPCookieProcessor(self.cookies))

    def request(self, page, fields=None, *, status=200, **query):
        if 'filter_status' in query:
            query['status'] = query.pop('filter_status')
        url = self.url + 'index.php?' + urlencode({'page': page, **query}, doseq=True)
        data = None if fields is None else urlencode(fields, doseq=True).encode()
        try:
            response = self.opener.open(url, data, timeout=10)
        except HTTPError as error:
            response = error
        with response:
            body = response.read().decode('utf-8', errors='replace')
            assert response.code == status, (page, response.code, status, body[:350])
            return body, response.headers

    def form(self, page, expected, data, *, action=None, **query):
        body, _ = self.request(page, **query)
        form = FormFields(body).inputs
        fields = {'csrf': form['csrf'], **data}
        if action:
            fields['action'] = action
        return self.request(page, fields, status=expected, **query)


PASSWORD = 'Demo-workflow-74'


def test_accounts(db):
    hashed = subprocess.check_output([PHP, '-r', f"echo password_hash('{PASSWORD}', PASSWORD_DEFAULT);"],
                                     creationflags=HIDDEN).decode()
    db.sql(f"UPDATE users SET password_hash='{hashed}'")


def limited_account(db):
    password = secrets.token_hex(20)
    db.sql(f"CREATE USER 'lablink_app'@'127.0.0.1' IDENTIFIED BY '{password}';\n" +
           (PROJECT / 'database/app_grants.sql').read_text(encoding='utf-8'))
    db.php_env.update(LABLINK_TEST_USER='lablink_app', LABLINK_TEST_PASSWORD=password)
    return password


def login(url, account):
    client = Client(url)
    _, headers = client.form('login', 303, {'account': account, 'password': PASSWORD})
    return client, headers['Location']


def identity(db, url):
    client = Client(url)
    client.request('my-reservations', status=303)
    client.request('register', {'account': 'web_student', 'password': PASSWORD}, status=403)
    account = {'account': 'web_student', 'password': PASSWORD, 'confirm': PASSWORD}
    client.form('register', 422, {**account, 'confirm': 'wrong-confirmation'})
    client.form('register', 303, {**account, 'role': 'STAFF'})
    row, = db.sql("SELECT * FROM users WHERE account='web_student'")
    assert row['role'] == 'STUDENT' and row['password_hash'].startswith('$')
    client.form('register', 409, {**account, 'account': 'WEB_STUDENT'})
    client.form('login', 422, {**account, 'password': 'wrong-password'})
    old_session = next(iter(client.cookies)).value
    _, headers = client.form('login', 303, account)
    assert headers['Location'].endswith('page=my-reservations')
    cookie = next(iter(client.cookies))
    assert cookie.value != old_session and cookie.has_nonstandard_attr('HttpOnly')
    client.request('my-reservations')
    client.request('admin-dashboard', status=403)
    client.request('logout', status=405)
    token = FormFields(client.request('my-reservations')[0]).inputs['csrf']
    client.request('logout', {'csrf': token}, status=303)
    client.request('my-loans', status=303)
    client.form('login', 422, {'account': 'inactive_student', 'password': PASSWORD})
    staff, destination = login(url, 'lab_staff')
    assert destination.endswith('page=admin-dashboard')
    staff.request('admin-dashboard')
    staff.request('my-loans', status=403)
    db.sql("UPDATE users SET account_status='DISABLED' WHERE account='lab_staff'")
    staff.request('admin-dashboard', status=303)
    db.sql("UPDATE users SET account_status='ACTIVE' WHERE account='lab_staff'")


def workflows(db, url):
    guest = Client(url)
    assert 'campus-editorial.webp' in guest.request('home')[0]
    slot, = db.sql("""SELECT DATE_FORMAT(NOW() + INTERVAL 1 DAY, '%Y-%m-%dT10:00') AS start,
        DATE_FORMAT(NOW() + INTERVAL 1 DAY, '%Y-%m-%dT11:00') AS end""")
    assert 'LabLink Camera' in guest.request('catalog', q='Camera', category=1, location=1, **slot)[0]
    public, _ = guest.request('model-detail', id=1, **slot)
    assert 'CAM-001' in public and 'student_a' not in public
    student, _ = login(url, 'student_a')
    other, _ = login(url, 'student_b')
    staff, _ = login(url, 'lab_staff')
    student.form('model-detail', 303, {'model_id': 1, **slot}, action='save', id=1)
    assert 'LabLink Camera' in student.request('favorites')[0]
    student.form('favorites', 303, {'model_id': 1}, action='unsave')
    assert not db.sql('SELECT * FROM favorites WHERE user_id=1 AND model_id=1')
    student.form('model-detail', 303, {'asset_ids[]': [1], **slot}, action='select', id=1)
    student.form('model-detail', 303, {'asset_ids[]': [2], **slot}, action='select', id=2)
    html, _ = student.request('reservation-create')
    assert 'CAM-001' in html and 'MIC-001' in html
    fields = FormFields(html).inputs
    booking = {'csrf': fields['csrf'], 'action': 'reserve', 'asset_ids[]': [1, 2],
               'request_key': fields['request_key'], 'purpose': 'Course project filming', **slot}
    _, first = student.request('reservation-create', booking, status=303)
    _, replay = student.request('reservation-create', {**booking, 'asset_ids[]': [2, 1]}, status=303)
    assert first['Location'] == replay['Location']
    reservation = int(first['Location'].split('id=')[1])
    assert 'Course project filming' in student.request('reservation-detail', id=reservation)[0]
    assert 'Reserved for this slot' in guest.request('model-detail', id=1, **slot)[0]
    other.request('reservation-detail', status=404, id=reservation)
    other_token = FormFields(other.request('my-reservations')[0]).inputs['csrf']
    other.request('reservation-detail', {'csrf': other_token, 'action': 'cancel'}, status=404, id=reservation)
    other.form('reservation-create', 409, {**booking, 'csrf': other_token, 'asset_ids[]': [1, 3],
                                           'request_key': 'other-atomic'}, action='reserve')
    assert not db.sql("SELECT * FROM reservations WHERE request_key='other-atomic'")
    student.form('reservation-detail', 303, {}, action='cancel', id=reservation)
    qty, = db.sql(f"""SELECT COUNT(*) AS total, MIN(actor_id) AS actor FROM reservation_events
        WHERE reservation_id={reservation} AND event_type='CANCELLED'""")
    assert qty == {'total': '1', 'actor': '1'}
    other.form('reservation-create', 303, {**booking, 'csrf': other_token, 'request_key': 'other-success'}, action='reserve')

    db.sql("""INSERT INTO reservations (reservation_no, user_id, starts_at, ends_at, request_key, purpose)
        VALUES ('WORKFLOW-PICKUP', 1, NOW()-INTERVAL 5 MINUTE, NOW()+INTERVAL 30 MINUTE, 'pickup', 'Counter rehearsal');
        SET @id = LAST_INSERT_ID();
        INSERT INTO reservation_items (reservation_id,asset_id) VALUES (@id,1),(@id,2);
        INSERT INTO reservation_events (reservation_id,actor_id,event_type,note)
            VALUES (@id,1,'CREATED','Counter rehearsal')""")
    row, = db.sql("SELECT reservation_id FROM reservations WHERE reservation_no='WORKFLOW-PICKUP'")
    pickup = int(row['reservation_id'])
    issue = {'verified_account': 'student_a', 'tags': 'CAM-001,MIC-001'}
    staff.form('admin-circulation', 422, {**issue, 'tags': 'CAM-001'}, action='checkout', id=pickup)
    assert not db.sql('SELECT * FROM loans')
    staff.form('admin-circulation', 303, issue, action='checkout', id=pickup)
    staff.form('admin-circulation', 303, issue, action='checkout', id=pickup)
    loans = db.sql("SELECT loan_id, reservation_item_id FROM loans ORDER BY loan_id")
    assert len(loans) == 2
    student.form('reservation-detail', 409, {}, action='cancel', id=pickup)
    staff.form('admin-circulation', 303, {'loan_id': loans[0]['loan_id'], 'condition': 'OK'}, action='return', id=pickup)
    state, = db.sql(f'SELECT status FROM reservations WHERE reservation_id={pickup}')
    assert state['status'] == 'IN_USE'
    staff.form('admin-circulation', 422, {'loan_id': loans[1]['loan_id'], 'condition': 'DAMAGED'}, action='return', id=pickup)
    assert not db.sql('SELECT * FROM maintenance_tickets')
    damaged = {'loan_id': loans[1]['loan_id'], 'condition': 'DAMAGED', 'reason': 'Microphone cable connector damaged'}
    staff.form('admin-circulation', 303, damaged, action='return', id=pickup)
    staff.form('admin-circulation', 303, damaged, action='return', id=pickup)
    state, = db.sql(f'SELECT status FROM reservations WHERE reservation_id={pickup}')
    assert state['status'] == 'COMPLETED'
    ticket, = db.sql("""SELECT t.ticket_id, a.asset_status, a.asset_tag FROM maintenance_tickets t JOIN assets a USING (asset_id)
        JOIN loans l ON l.damage_ticket_id=t.ticket_id""")
    assert ticket['asset_status'] == 'Broken' and ticket['asset_tag'] == 'MIC-001'
    assert 'Affected upcoming bookings' in staff.request('admin-maintenance', id=ticket['ticket_id'])[0]
    assert 'Damaged' in guest.request('model-detail', id=2, **slot)[0]
    staff.form('admin-maintenance', 303, {}, action='start', id=ticket['ticket_id'])
    close = {'outcome': 'RESTORED', 'resolution': 'Replaced the connector and tested signal'}
    staff.form('admin-maintenance', 409, {**close, 'outcome': 'RETIRED'}, action='close', id=ticket['ticket_id'])
    staff.form('admin-maintenance', 303, close, action='close', id=ticket['ticket_id'])
    assert db.sql("SELECT asset_status FROM assets WHERE asset_tag='MIC-001'")[0]['asset_status'] == 'Idle'

    staff.form('admin-assets', 303, {'category_name': 'Lighting'}, action='add-category', view='add-model')
    staff.form('admin-assets', 303, {'location_name': 'Workshop desk'}, action='add-location', view='add-unit')
    staff.form('admin-assets', 303, {'category': 2, 'brand': 'LabLink', 'model_name': 'LED Panel'}, action='add-model', view='add-model')
    asset = {'model': 3, 'location': 1, 'asset_tag': 'LIGHT-001'}
    staff.form('admin-assets', 303, asset, action='add-unit', view='add-unit')
    staff.form('admin-assets', 409, asset, action='add-unit', view='add-unit')
    installed, = db.sql("SELECT asset_id FROM assets WHERE asset_tag='LIGHT-001'")
    staff.form('admin-assets', 303, {'asset_id': installed['asset_id'], 'location': 2, 'tag': 'LIGHT-001'},
               action='move', q='LIGHT-001')
    assert 'Workshop desk' in guest.request('model-detail', id=3)[0]
    _, maintenance = staff.form('admin-maintenance', 303, {'asset_tag': 'LIGHT-001', 'reason': 'Inspection required'}, action='open')
    ticket_id = int(maintenance['Location'].split('id=')[1])
    staff.form('admin-maintenance', 303, {'outcome': 'RETIRED', 'resolution': 'Housing cannot be repaired'},
               action='close', id=ticket_id)
    assert 'Retired' in staff.request('admin-maintenance', asset='LIGHT-001', filter_status='CLOSED')[0]
    assert 'LabLink LED Panel' not in guest.request('catalog', q='LIGHT-001')[0]
    assert 'WORKFLOW-PICKUP' in staff.request('admin-reservations', q='WORKFLOW-PICKUP')[0]
    assert 'WORKFLOW-PICKUP' in staff.request('admin-circulation', account='student_a', asset='MIC-001')[0]
    assert 'MIC-001' in student.request('my-loans')[0]
    report, _ = staff.request('admin-analytics', category=1)
    assert 'data-query-time' in report and 'LabLink Camera' in report


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--browser', nargs=3, metavar=('PLAYWRIGHT_DIR', 'CHROME_EXE', 'SCREENSHOT_DIR'),
                        help='Also exercise Chrome layout, locale, keyboard and browsing with Playwright')
    args = parser.parse_args()
    with isolated_instance() as db:
        test_accounts(db)
        limited_account(db)
        with apache(db) as url:
            identity(db, url)
            print('F01: registration, CSRF, case-insensitive uniqueness, session rotation, role and logout passed.')
            workflows(db, url)
            print('F02–F08: catalogue, favorites, reservation replay/rollback, owner cancellation, issue/return, inventory, maintenance and reports passed.')
            if args.browser:
                subprocess.run(['node', PROJECT / 'tests/browser.mjs', url, *args.browser],
                               check=True, creationflags=HIDDEN, timeout=90)
