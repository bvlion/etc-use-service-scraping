"""Test the PHP entry point against local ETC and Slack fixtures."""

import datetime
import hashlib
import json
import os
from pathlib import Path
import shutil
import ssl
import subprocess
import tempfile
import threading
from http.server import BaseHTTPRequestHandler, HTTPServer
from urllib.parse import parse_qs
from zoneinfo import ZoneInfo

CODE = Path(__file__).resolve().parent
PHP = shutil.which(os.environ.get("PHP_BINARY", "php"))
if PHP is None or subprocess.run(
    [PHP, "-r", "exit(PHP_MAJOR_VERSION === 8 && PHP_MINOR_VERSION === 5 ? 0 : 1);"],
    check=False,
).returncode != 0:
    raise SystemExit("PHP 8.5系のCLIを使用してください。PHP_BINARYで実行ファイルを指定できます。")
LOGIN = "/etc/R?funccode=1013000000&nextfunc=1013000000"
EXPORT = "/etc/R?funccode=1013000000&nextfunc=1013500000"
LOGIN_FORM = f"""<form name="frm">
<input name="risLoginId"><input name="risPassword" type="password">
<input type="hidden" name="p" value="secret-token">
<input type="button" name="focusTarget" onclick="submitPage('frm','{LOGIN}');">
</form>"""
AUTHENTICATED = '<a href="/logout">ログアウト</a><form name="frm"></form>'
CSV_HEADER = (
    "利用年月日（自）,時分（自）,利用年月日（至）,時分（至）,利用ＩＣ（自）,利用ＩＣ（至）,"
    "割引前料金,ＥＴＣ割引額,通行料金,還元額適用料金,後納料金,車種,車両番号,ＥＣカード番号,備考\r\n"
).encode("shift_jis")
CSV_ROWS = (
    "2026/12/01,12:00,2026/12/01,13:00,入口,出口,,,1234,,,,,,\r\n"
    ',,2026/12/02,10:00,,"第一\r\n出口",,,,,,,,,\r\n'
    ',,2026/12/02,13:00,"","道路,「中央」""Ａ""",,,"",,,,,,\r\n'
).encode("shift_jis")
CSV = CSV_HEADER + CSV_ROWS
# The text and digests are based on the Ruby CSV reader and formatter.
OLD = "入: 2026/12/01 12:00 = 入口\n出: 2026/12/01 13:00 = 出口\n暫定金額: 1,234 円\n"
NEW = '入:  = \n出: 2026/12/02 13:00 = 道路,「中央」"Ａ"\n暫定金額:  円\n'
MIDDLE = '入: \n出: 2026/12/02 10:00 = 第一\r\n出口\n暫定金額: \n'
OLD_HASH = hashlib.sha256(OLD.encode()).hexdigest() + "\n"
NEW_HASH = hashlib.sha256(NEW.encode()).hexdigest() + "\n"


class Fixture(BaseHTTPRequestHandler):
    def log_message(self, *_):
        pass

    def reply(self, body, status=200, content="text/html; charset=x-euc-jp", **headers):
        if isinstance(body, str):
            body = body.encode("euc_jp")
        self.send_response(status)
        self.send_header("Content-Type", content)
        self.send_header("Content-Length", str(len(body)))
        for name, value in headers.items():
            self.send_header(name.replace("_", "-"), value)
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):
        requests.append(self.path)
        if self.path == LOGIN:
            if scenario == "access denied":
                return self.reply("secret response", status=403)
            if scenario == "unknown charset":
                return self.reply(LOGIN_FORM, content="text/html; charset=secret-charset")
            return self.reply(LOGIN_FORM, Set_Cookie="session=secret-cookie; Path=/")
        assert self.headers.get("Cookie") == "session=secret-cookie"
        if self.path == "/signed-in":
            return self.reply(AUTHENTICATED)
        assert self.path == "/export.csv"
        self.reply(CSV, content="text/csv")

    def do_POST(self):
        requests.append(self.path)
        data = parse_qs(self.rfile.read(int(self.headers["Content-Length"])).decode(), encoding="euc_jp")
        if self.path == "/slack":
            assert state.read_text() == initial
            deliveries.append(json.loads(data["payload"][0]))
            if scenario == "Slack fails":
                return self.reply("secret response", 500)
            if scenario == "Slack rejects with HTTP 200":
                return self.reply("secret response")
            return self.reply("ok", content="text/plain")
        assert self.headers.get("Cookie") == "session=secret-cookie"
        if self.path == LOGIN:
            assert data == {"risLoginId": ["secret-user"], "risPassword": ["secret-password"], "p": ["secret-token"]}
            if scenario == "foreign redirect":
                return self.reply("", 302, Location="https://example.invalid/foreign")
            if scenario == "credential redirect":
                return self.reply("", 307, Location="/signed-in")
            if scenario == "additional authentication":
                return self.reply("<h2>追加認証</h2>" + AUTHENTICATED)
            return self.reply("", 302, Location="/signed-in")
        if self.path == "/form.csv":
            assert data == {"期間": ["今月"], "checked": ["yes"], "mode": ["csv"]}, data
            return self.reply(CSV, content="text/csv")
        if self.path == "/script.csv":
            assert data == {"period": ["今月"]}, data
            return self.reply(CSV, content="text/csv")
        assert self.path == EXPORT and not data
        if scenario == "download link":
            return self.reply('<a href="/export.csv">ファイル</a>')
        if scenario == "positional link":
            return self.reply("""<center><div></div><div><ul>
                <li>1</li><li>2</li><li>3</li><li>4</li><li>5</li>
                <li><a href="#" onclick="submitPage('frm','/unrelated');">別の操作</a></li>
                </ul></div></center><form name="frm"></form>""")
        if scenario == "CSV metadata on unrelated links":
            return self.reply("""<form name="frm"></form>
                <a href="/file.csv" onclick="submitPage('frm','/unrelated');">別の操作</a>
                <a href="/unrelated" download="file.csv">別の操作</a>
                <a href="/unrelated">利用明細CSV設定</a>""")
        if scenario == "ETC JavaScript form":
            return self.reply("""<form name="download"><input name="period" value="今月" type="hidden"></form>
                <a href="#" onclick="submitOpenPage('download','/script.csv','self'); return false;">
                利用明細ＣＳＶ出力</a>""")
        if scenario == "HTML form":
            return self.reply('''<form id="output" action="/wrong" method="get">
                <select name="期間"><option value="先月">先月</option><option selected value="今月">今月</option></select>
                <fieldset disabled><input name="disabled" value="omit"></fieldset>
                <input type="checkbox" name="checked" value="yes" checked>
                <input type="checkbox" name="unchecked" value="omit">
                </form><button type="submit" form="output" formaction="/form.csv" formmethod="post"
                name="mode" value="csv">利用明細CSV出力</button>''')
        if scenario == "empty CSV":
            return self.reply(CSV_HEADER, content="text/csv")
        if scenario == "wrong CSV header":
            return self.reply(b"x,x,x,x,x,x,x,x,x,x,x,x,x,x,x\r\n" + CSV_ROWS, content="text/csv")
        if scenario == "reordered CSV header":
            columns = CSV_HEADER.split(b",")
            columns[0], columns[1] = columns[1], columns[0]
            return self.reply(b",".join(columns) + CSV_ROWS, content="text/csv")
        if scenario == "extra CSV column":
            return self.reply(CSV_HEADER + CSV_ROWS.rstrip(b"\r\n") + b",extra\r\n", content="text/csv")
        if scenario == "invalid CSV":
            return self.reply(CSV_HEADER + b"broken,row", content="text/csv")
        return self.reply(CSV, content="text/csv")


with (
    tempfile.TemporaryDirectory() as temporary,
    HTTPServer(("127.0.0.1", 0), Fixture) as etc,
    HTTPServer(("127.0.0.1", 0), Fixture) as slack,
):
    home = Path(temporary)
    cert = home / "cert.pem"
    key = home / "key.pem"
    subprocess.run(
        ["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "2", "-subj", "/CN=localhost",
         "-addext", "subjectAltName=DNS:localhost", "-keyout", key, "-out", cert],
        check=True, capture_output=True,
    )
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    context.load_cert_chain(cert, key)
    slack.socket = context.wrap_socket(slack.socket, server_side=True)
    for server in (etc, slack):
        threading.Thread(target=server.serve_forever, daemon=True).start()

    data_dir = home / "etc-use-service-scraping"
    data_dir.mkdir(mode=0o700)
    scripts = data_dir / "code" / "php"
    scripts.mkdir(parents=True, mode=0o700)
    (scripts / "vendor").symlink_to(CODE / "vendor", target_is_directory=True)
    logs = data_dir / "logs"
    logs.mkdir(mode=0o700)
    state = data_dir / "before_hash.txt"
    download = (CODE / "download.php").read_text()
    assert download.count("https://www2.etc-meisai.jp") == 1
    (scripts / "download.php").write_text(download.replace("https://www2.etc-meisai.jp", f"http://127.0.0.1:{etc.server_port}"))
    job = (CODE / "fetch_csv.php").read_text()
    # TLS still verifies the test host; only the fixture CA is added.
    (scripts / "fetch_csv.php").write_text(job.replace("CURLOPT_TIMEOUT => 30,", f"CURLOPT_TIMEOUT => 30, CURLOPT_CAINFO => '{cert}',"))
    launcher = (CODE / "run-hourly.sh").read_text()
    (scripts / "run-hourly.sh").write_text(launcher.replace("/usr/bin/php8.5", PHP))

    config = home / ".config/etc-use-service-scraping/check.env"
    config.parent.mkdir(parents=True)
    config.write_text(
        f"USER_ID='secret-user'\nPASSWORD='secret-password'\nSLACK_WEBHOOK_URL='https://localhost:{slack.server_port}/slack'\n"
        "SUCCESS_CHANNEL='#new'\nSUCCESS_ICON_URL='https://example.invalid/new.png'\n"
        "ERROR_CHANNEL='#errors'\nERROR_ICON_URL='https://example.invalid/errors.png'\n"
    )
    today = datetime.datetime.now(ZoneInfo("Asia/Tokyo")).date()
    retained = logs / f"{today - datetime.timedelta(days=90)}.jsonl"
    expired = logs / f"{today - datetime.timedelta(days=91)}.jsonl"
    retained.touch()
    expired.touch()
    (logs / "unrelated.jsonl").touch()
    deliveries, requests = [], []
    blocked_log = logs / f"{today}.jsonl"
    blocked_log.mkdir()
    result = subprocess.run(
        ["/bin/bash", scripts / "run-hourly.sh"], cwd="/", timeout=10,
        env={"HOME": str(home), "PATH": "/usr/bin:/bin", "NO_PROXY": "localhost,127.0.0.1"},
        capture_output=True, text=True,
    )
    assert result.returncode == 1 and result.stdout == ""
    assert result.stderr.strip() == "実行ログを開けませんでした。"
    assert not requests and not deliveries and not state.exists()
    blocked_log.rmdir()
    print("PASS unavailable log stops before any request")
    cases = [
        ("download link", "--check", 0, "success", None, "", False),
        ("positional link", "--check", 1, "failure", None, "CSV出力の表示やリンク", False),
        ("CSV metadata on unrelated links", "--check", 1, "failure", None, "CSV出力の表示やリンク", False),
        ("HTML form", "--check", 0, "success", None, "", False),
        ("ETC JavaScript form", "--check", 0, "success", None, "", False),
        ("new", "notify", 0, "success", "#new", "", True),
        ("unchanged", "notify", 0, "success", None, "", False),
        ("empty CSV", "notify", 0, "success", None, "", False),
        ("invalid state", "notify", 1, "failure", "#errors", "読み取れません", False),
        ("matching state", "--check", 0, "success", None, "", False),
        ("missing state match", "--check", 1, "success", None, "取得範囲", False),
        ("Slack fails", "notify", 1, "success", "#new", "Slack通知の成功", False),
        ("Slack rejects with HTTP 200", "notify", 1, "success", "#new", "Slack通知の成功", False),
        ("access denied", "notify", 1, "failure", "#errors", "アクセスを拒否", False),
        ("additional authentication", "--check", 1, "failure", None, "追加認証", False),
        ("foreign redirect", "--check", 1, "failure", None, "同一オリジン", False),
        ("credential redirect", "--check", 1, "failure", None, "HTTP 307", False),
        ("unknown charset", "--check", 1, "failure", None, "文字コード", False),
        ("wrong CSV header", "notify", 1, "failure", "#errors", "見出し", False),
        ("reordered CSV header", "notify", 1, "failure", "#errors", "見出し", False),
        ("invalid CSV", "notify", 1, "failure", "#errors", "列数", False),
        ("extra CSV column", "notify", 1, "failure", "#errors", "列数", False),
        ("missing config", "--check", 1, "failure", None, "check.env", False),
    ]
    for scenario, mode, exit_code, csv_result, channel, reason, updates_state in cases:
        deliveries.clear()
        requests.clear()
        initial = {
            "unchanged": NEW_HASH,
            "missing state match": "0" * 64 + "\n",
            "invalid state": "invalid\n",
        }.get(scenario, OLD_HASH)
        state.write_text(initial)
        if scenario == "missing config":
            config.unlink()
        arguments = ["--check"] if mode == "--check" else []
        result = subprocess.run(
            ["/bin/bash", scripts / "run-hourly.sh", *arguments], cwd="/", timeout=10,
            env={"HOME": str(home), "PATH": "/usr/bin:/bin", "NO_PROXY": "localhost,127.0.0.1"},
            capture_output=True, text=True,
        )
        assert result.returncode == exit_code, (scenario, result)
        output = result.stdout + result.stderr
        persisted = max(logs.glob("[0-9]*.jsonl"))
        record = json.loads(persisted.read_text().splitlines()[-1])
        if exit_code == 0 and mode == "notify":
            assert output == ""
        else:
            assert json.loads(output) == record
        assert record["mode"] == mode.removeprefix("--") and record["csv"] == csv_result and record["exit"] == exit_code
        assert record["started_at"].endswith("+09:00") and record["elapsed_ms"] >= 0
        assert reason in (record["reason"] or "")
        assert all(secret not in persisted.read_text() + output for secret in ("secret-", "入口", "中央"))
        assert len(deliveries) == int(channel is not None), (scenario, deliveries)
        if channel == "#new":
            assert deliveries[0] == {
                "channel": "#new", "icon_url": "https://example.invalid/new.png", "username": "ETC 利用明細 scraper",
                "text": "新しい ETC の利用が確認されました！\n\n" + NEW + "\n\n" + MIDDLE,
            }
        if channel == "#errors":
            assert deliveries[0]["channel"] == "#errors" and deliveries[0]["icon_url"].endswith("/errors.png")
            assert deliveries[0]["text"].endswith(record["reason"])
        if scenario == "missing config":
            assert not requests
        if scenario == "invalid state":
            assert requests == ["/slack"]
        if scenario in ("foreign redirect", "credential redirect"):
            assert requests == [LOGIN, LOGIN]
        if scenario in ("positional link", "CSV metadata on unrelated links"):
            assert requests == [LOGIN, LOGIN, "/signed-in", EXPORT]
        assert state.read_text() == (NEW_HASH if updates_state else initial)
        assert not (state.parent / "before_hash.txt.pending").exists()
        assert not list(data_dir.rglob("*.csv"))
        assert retained.is_file() and not expired.exists() and (logs / "unrelated.jsonl").is_file()
        assert persisted.stat().st_mode & 0o777 == 0o600
        print("PASS", scenario)
    print(f"{len(cases) + 1} cases passed")
