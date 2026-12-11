#!/usr/bin/env bash
#
# study-live-deploy.sh — runs INSIDE the ZID OpenShift pod. Installs the RAG study backend on
# the LIVE app (/var/www/lehrprojekt-backend) in phase OFF. It never arms the study: arming is a
# separate, deliberate step printed at the end.
#
#   EXPECT=<sha256> bash /var/www/study-live-deploy.sh
#
# Order (stops at the first failure; nothing is changed before step 4):
#   0. guards: live app present, ROSTER_KEY set, CORPUS_KEY findable (env, live .env, pilot .env)
#   1. live row counts + which study migrations the database already has (read-only)
#   2. download + sha256 gate; unpack
#   3. open the sealed index and roster, check them
#   4. back up: code tarball (without vendor/) + copies of the students and history TABLES
#   5. migrations: ONLY the study's files, taken from the release (--realpath), one at a time,
#      after verifying an EMPTY table prefix - run by the CURRENT live code, BEFORE the new code
#      arrives. They only add nullable columns and new tables, which the current code ignores,
#      so live keeps answering throughout. The other way round, the new code wrote to columns
#      that did not exist yet (a 500 after the model had answered), and a failed migration
#      left it there. Never a bare `migrate`: the live migrations table does not match the
#      repo (schema drift), and a bare run could try to replay old create-table migrations.
#   6. code overlay into the live app (keeps .env, vendor/, storage/, composer.phar; the study
#      release deletes no file that main has, so an overlay leaves nothing stale)
#   7. .env: study keys added if missing (never overwritten), model and budget moved off the
#      exact pre-study values only, STUDY_PHASE=off unless already set, arm override forced off
#   8. roster import, kb:status, study:status, live row counts again
set -euo pipefail

REPO="lakhi/statsbot"
TAG="study-live"
ASSET="statsbot-study-live.tgz"
APP="/var/www/lehrprojekt-backend"
PILOT_ENV="/var/www/lehrprojekt-backend-rag/.env"
STATE="/var/www/.study-live-sha"
LOG="/var/www/study-live-deploy.log"
BASE="https://github.com/${REPO}/releases/download/${TAG}"
# the study model, chosen in the 10 Dec 2026 comparison and preregistered
STUDY_DEPLOYMENT="${STUDY_DEPLOYMENT:-statsbot-6.1-terra}"
STUDY_MODEL="${STUDY_MODEL:-gpt-6.1-terra}"
MIGRATIONS=(
  2026_09_02_120000_add_retrieval_provenance_to_history_table.php
  2026_09_11_100000_create_roster_table.php
  2026_09_11_100100_create_allocation_slot_table.php
  2026_09_11_100200_add_arm_to_students_table.php
  2026_09_11_100300_add_arm_to_history_table.php
  2026_11_25_100000_add_citations_to_history_table.php
  2026_12_10_100000_key_roster_by_hmac.php
  2026_12_10_100100_add_study_analysis_columns.php
)

log() { echo "[$(date '+%Y-%m-%d %H:%M:%S')] $*" | tee -a "$LOG"; }
die() { log "ABORT: $*"; exit 1; }
envval() { sed -n "s/^$1=//p" "$2" 2>/dev/null | tail -n1; }

tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
log "=== study-live deploy start (pod $(hostname)) ==="

# --- 0. guards ---
[ -d "$APP" ] && [ -f "$APP/.env" ] || die "live app or its .env missing at $APP — wrong pod?"
[ -n "$(envval ROSTER_KEY "$APP/.env")" ] || die "the live .env has no ROSTER_KEY. Paste it once:
    read -rsp 'ROSTER_KEY: ' k && echo && printf 'ROSTER_KEY=%s\n' \"\$k\" >> $APP/.env && unset k
then re-run this deploy."
corpus_key="${CORPUS_KEY:-$(envval CORPUS_KEY "$APP/.env")}"
[ -n "$corpus_key" ] || corpus_key="$(envval CORPUS_KEY "$PILOT_ENV")"
[ -n "$corpus_key" ] || die "no CORPUS_KEY (env, live .env or pilot .env) to open the sealed index and roster"
[ "$(envval DB_PREFIX "$APP/.env")" = "" ] || die "the live .env sets DB_PREFIX — this is not the live app"

# --- 1. read-only look at the live database ---
cat > "$tmp/db.php" <<'PHP'
<?php
// Read-only unless argv[2] = backup. argv[1] = the .env to read.
$env = [];
foreach (file($argv[1]) as $l) {
    if (preg_match('/^\s*([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)$/', $l, $m)) { $env[$m[1]] = trim(trim($m[2]), "\"'"); }
}
$p = new PDO("mysql:host={$env['DB_HOST']};dbname={$env['DB_DATABASE']}", $env['DB_USERNAME'], $env['DB_PASSWORD'],
             [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$mode = $argv[2] ?? 'count';
if ($mode === 'count') {
    printf('history=%d students=%d', $p->query('SELECT COUNT(*) FROM history')->fetchColumn(),
        $p->query('SELECT COUNT(*) FROM students')->fetchColumn());
} elseif ($mode === 'ran') {
    echo implode("\n", $p->query("SELECT migration FROM migrations WHERE migration LIKE '2026\\_%'")->fetchAll(PDO::FETCH_COLUMN));
} elseif ($mode === 'backup') {
    $ts = $argv[3];
    foreach (['students', 'history'] as $t) {
        $p->exec("CREATE TABLE {$t}_bak_{$ts} AS SELECT * FROM {$t}");
        printf("%s_bak_%s=%d ", $t, $ts, $p->query("SELECT COUNT(*) FROM {$t}_bak_{$ts}")->fetchColumn());
    }
}
PHP
before="$(php "$tmp/db.php" "$APP/.env" count)" || die "cannot read the live database"
log "LIVE tables before: $before"
ran="$(php "$tmp/db.php" "$APP/.env" ran)"
log "study migrations already recorded in the live database: $( [ -n "$ran" ] && echo "$ran" | tr '\n' ' ' || echo none)"

# --- 2. download + integrity gate ---
curl -fsSL "${BASE}/${ASSET}" -o "$tmp/$ASSET"
got="$(sha256sum "$tmp/$ASSET" | awk '{print $1}')"
if [ -n "${EXPECT:-}" ]; then want="$EXPECT"; src="caller (EXPECT)"; else
  curl -fsSL "${BASE}/${ASSET}.sha256" -o "$tmp/$ASSET.sha256"; want="$(awk '{print $1}' "$tmp/$ASSET.sha256")"; src="release .sha256"; fi
[ "$got" = "$want" ] || die "sha256 mismatch — got $got, expected $want (from $src)"
log "integrity OK ($src): $got"
mkdir -p "$tmp/x" && tar xzf "$tmp/$ASSET" -C "$tmp/x"
[ -d "$tmp/x/backend" ] || die "tarball has no backend/ — wrong asset?"

# --- 3. open the sealed index and roster BEFORE anything is applied ---
cat > "$tmp/unseal.php" <<'PHP'
<?php
// b"SBKB1" | 12-byte nonce | ciphertext | 16-byte tag, AES-256-GCM, plaintext NAME as AAD (tools/kb/seal.py).
// The key comes from the environment, never argv. argv: files...
ini_set('memory_limit', '1G');
$key = base64_decode((string) getenv('CORPUS_KEY'), true);
if ($key === false || strlen($key) !== 32) { fwrite(STDERR, "CORPUS_KEY is not 32 base64 bytes\n"); exit(2); }
foreach (array_slice($argv, 1) as $f) {
    $name = basename($f, '.enc'); $raw = file_get_contents($f);
    $plain = substr($raw, 0, 5) === 'SBKB1'
        ? openssl_decrypt(substr($raw, 17, -16), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 5, 12), substr($raw, -16), $name)
        : false;
    if ($plain === false) { fwrite(STDERR, "$name: decryption REFUSED - wrong key, altered or renamed\n"); exit(4); }
    file_put_contents(dirname($f)."/$name", $plain); unlink($f);
}
PHP
KB="$tmp/x/backend/storage/app/kb"; RO="$tmp/x/backend/storage/app/roster"
[ -f "$KB/kb-corpus.json.enc" ] && [ -f "$KB/kb-corpus.f32.enc" ] && [ -f "$RO/roster.csv.enc" ] \
  || die "the release lacks the sealed index or roster"
CORPUS_KEY="$corpus_key" php "$tmp/unseal.php" "$KB"/*.enc "$RO/roster.csv.enc" > "$tmp/unseal.out" 2>&1 \
  || die "could not open the sealed files: $(cat "$tmp/unseal.out")"
unset corpus_key
php -r '$m = json_decode(file_get_contents($argv[1]), true);
  if (!is_array($m) || count($m["chunks"] ?? []) !== (int) $m["count"] || filesize($argv[2]) !== $m["count"] * $m["dims"] * 4) { fwrite(STDERR, "index inconsistent\n"); exit(6); }
  printf("%s@%s, %d chunks x %d dims, sidecar sha256 %s\n", $m["doc_id"], $m["built_at"], $m["count"], $m["dims"], substr(hash_file("sha256", $argv[1]), 0, 12));' \
  "$KB/kb-corpus.json" "$KB/kb-corpus.f32" > "$tmp/kb.out" || die "index check failed"
log "index decrypted and checked: $(cat "$tmp/kb.out")"
mv "$RO/roster.csv" "$tmp/roster.csv"; rmdir "$RO" 2>/dev/null || true
log "roster opened: $(awk -F, 'NR>1 {n[$2]++} END {printf "bachelor=%d master=%d", n["bachelor"], n["master"]}' "$tmp/roster.csv")"

# --- 4. backups: code (vendor/ is untouched, so not needed) and the two live tables ---
ts="$(date '+%Y%m%d%H%M%S')"
tar czf "/var/www/live-backend-backup-${ts}.tgz" -C /var/www --exclude='lehrprojekt-backend/vendor' \
    --exclude='lehrprojekt-backend/storage/logs' lehrprojekt-backend
log "code backup: /var/www/live-backend-backup-${ts}.tgz"
log "table backups: $(php "$tmp/db.php" "$APP/.env" backup "$ts")"

# --- 5. migrations: the study's files only, run by the CURRENT code, before the overlay ---
# The prefix check boots the app that is about to run them - still the old one.
effective="$(cd "$APP" && php -r 'require "vendor/autoload.php"; $app = require "bootstrap/app.php";
  $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
  echo "[".config("database.connections.".config("database.default").".prefix")."]";' 2>"$tmp/prefix.err")" \
  || { cat "$tmp/prefix.err" | tee -a "$LOG"; die "could not boot the app to check the table prefix"; }
[ "$effective" = "[]" ] || die "effective table prefix is $effective, expected empty — not the live app"
MIG="$tmp/x/backend/database/migrations"
for m in "${MIGRATIONS[@]}"; do
  [ -f "$MIG/$m" ] || die "the release lacks the migration $m"
  if echo "$ran" | grep -qx "${m%.php}"; then log "migration already ran: $m"; continue; fi
  log "migrating: $m"
  if ! (cd "$APP" && php artisan migrate --realpath --path="$MIG/$m" --force --no-interaction) > "$tmp/m.out" 2>&1; then
    cat "$tmp/m.out" | tee -a "$LOG"
    die "migration $m FAILED — the live CODE was not touched and keeps answering (it ignores the added tables and columns). Fix, then re-run this deploy: migrations that ran are skipped."
  fi
  sed 's/^/    /' "$tmp/m.out" | tee -a "$LOG"
done

# --- 6. code overlay ---
cp -R "$tmp/x/backend"/. "$APP/"
rm -f "$APP/bootstrap/cache/"*.php
mkdir -p "$APP/storage/framework/cache/data" "$APP/storage/framework/sessions" "$APP/storage/framework/views" "$APP/storage/logs"
chmod -R ug+rwX "$APP/storage" "$APP/bootstrap/cache"
log "code applied (package manifest cleared for local rediscovery)"

# --- 7. .env ---
ensure_env() { grep -q "^$1=" "$APP/.env" && return 0; [ -z "$(tail -c1 "$APP/.env")" ] || echo >> "$APP/.env"; echo "$1=$2" >> "$APP/.env"; log ".env: added $1=$2"; }
set_env() { if grep -q "^$1=" "$APP/.env"; then sed -i "s#^$1=.*#$1=$2#" "$APP/.env"; else
  [ -z "$(tail -c1 "$APP/.env")" ] || echo >> "$APP/.env"; echo "$1=$2" >> "$APP/.env"; fi; log ".env: $1=$2"; }
ensure_env RAG_ENABLED true
ensure_env RAG_INDEX_PATH "$APP/storage/app/kb/kb-corpus"
ensure_env RAG_TOP_K 3
ensure_env RAG_MIN_SCORE 0.35
ensure_env AZURE_EMBED_DEPLOYMENT statsbot-embed-3-large
ensure_env AZURE_EMBED_MODEL text-embedding-3-large
ensure_env AZURE_EMBED_API_VERSION 2024-10-21
ensure_env AZURE_EMBED_DIMENSIONS 3072
ensure_env AZURE_EMBED_TIMEOUT 10
ensure_env TUTOR_MAX_CITATIONS 3
ensure_env STUDY_PHASE off
ensure_env STUDY_ADMIN_UIDS lakhia92
[ "$(envval STUDY_ARM_OVERRIDE "$APP/.env")" = "false" ] || set_env STUDY_ARM_OVERRIDE false
cur_dep="$(envval AZURE_DEPLOYMENT "$APP/.env")"
if [ -z "$cur_dep" ] || [ "$cur_dep" = "statsbot_gpt-5-mini" ]; then
  set_env AZURE_DEPLOYMENT "$STUDY_DEPLOYMENT"; set_env AZURE_MODEL "$STUDY_MODEL"
  set_env AZURE_API_VERSION 2025-04-01-preview; set_env AZURE_REASONING_EFFORT low
fi
[ "$(envval AZURE_DEPLOYMENT "$APP/.env")" = "$STUDY_DEPLOYMENT" ] || log "WARNING: AZURE_DEPLOYMENT=$(envval AZURE_DEPLOYMENT "$APP/.env") — the study model is $STUDY_DEPLOYMENT"
cur_limit="$(envval TOKEN_LIMIT "$APP/.env")"
{ [ -z "$cur_limit" ] || [ "$cur_limit" = "50000" ]; } && set_env TOKEN_LIMIT 500000
[ "$(envval TOKEN_LIMIT "$APP/.env")" = "500000" ] || log "WARNING: TOKEN_LIMIT=$(envval TOKEN_LIMIT "$APP/.env") — the preregistered study budget is 500000"

# --- 8. roster, checks ---
if ! (cd "$APP" && php artisan study:roster-import "$tmp/roster.csv" --provenance=enrolment-2026-12-09) > "$tmp/r.out" 2>&1; then
  cat "$tmp/r.out" | tee -a "$LOG"; die "roster import failed"
fi
sed 's/^/    /' "$tmp/r.out" | tee -a "$LOG"
rm -f "$tmp/roster.csv"
if kb="$(cd "$APP" && php artisan kb:status 2>&1)"; then log "kb:status OK"; else log "WARNING: kb:status FAILED — the RAG arms would answer UNGROUNDED"; fi
echo "$kb" | sed 's/^/    /' | tee -a "$LOG"
(cd "$APP" && php artisan study:status) 2>&1 | sed 's/^/    /' | tee -a "$LOG"
log "LIVE tables after:  $(php "$tmp/db.php" "$APP/.env" count)  (before: $before; new chats during the deploy add rows)"
echo "$got" > "$STATE"
log "=== deploy done — phase $(envval STUDY_PHASE "$APP/.env"), model $(envval AZURE_DEPLOYMENT "$APP/.env") ==="

cat <<EOF

Check now: https://statsbot.univie.ac.at/ answers as before (phase off = everyone on the
control prompt), and "existing accounts on the roster" above is in the hundreds, not 0.

ARM the study (a separate, deliberate step - record the seed and the fingerprints):
  cd $APP && php artisan study:seed-study --seed=<integer>
  sed -i 's/^STUDY_PHASE=.*/STUDY_PHASE=study/' $APP/.env
  grep -q '^STUDY_OPENS_AT=' $APP/.env && sed -i 's/^STUDY_OPENS_AT=.*/STUDY_OPENS_AT=2026-12-14T00:00:00+01:00/' $APP/.env || echo 'STUDY_OPENS_AT=2026-12-14T00:00:00+01:00' >> $APP/.env
  php artisan study:status        # -> state ARMED | opens 2026-12-14T00:00:00+01:00

Roll back the CODE (the new tables and columns are additive; the old code ignores them):
  tar xzf /var/www/live-backend-backup-${ts}.tgz -C /var/www
EOF
