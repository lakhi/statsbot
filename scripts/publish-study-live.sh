#!/usr/bin/env bash
#
# publish-study-live.sh — package the RAG study BACKEND for the LIVE stack and publish it
# to a GitHub release. Runs on your Mac (needs gh authed; python3 with `cryptography`, or uv).
#
# Pod side: scripts/study-live-deploy.sh (installs into /var/www/lehrprojekt-backend, in
# phase OFF). The live FRONTEND is not in here: it ships with the existing deploy-frontend
# skill (scripts/publish-frontend.sh) once the study code is on main.
#
# DELIBERATELY SEPARATE from publish-rag-pilot.sh: different tag, different asset, different
# pod script. Nothing here can land on the pilot paths, and nothing there on live.
#
# The tarball carries:
#   backend/                               the app (vendor/ stays the live one: composer.lock unchanged)
#   backend/storage/app/kb/*.enc           the course-material index, SEALED (CORPUS_KEY)
#   backend/storage/app/roster/roster.csv.enc   the study roster, SEALED: uid_hash,level only
#
# The repository and its releases are public. Only ciphertext of the index and the roster may
# leave this machine; the leak guard below refuses anything else.
#
#   ROSTER_FILE=<csv uid_hash,level>   REQUIRED: the hashed roster (built outside the repo, never committed)
#   KB_INDEX=<path without extension>  default: ../statsbot-rag-build/index/kb-corpus
#   DRY_RUN=1                          build + check the tarball, skip git checks and upload
set -euo pipefail

REPO="lakhi/statsbot"
TAG="study-live"
ASSET="statsbot-study-live.tgz"
BACKEND_DIR="psy-lehrprojekt-backend-main"
DEPLOY_SCRIPT="scripts/study-live-deploy.sh"
PODS_LIST="https://console-openshift-console.web.univie.ac.at/k8s/ns/lehrprojeg67/pods"

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

KB_INDEX="${KB_INDEX:-$(dirname "$ROOT")/statsbot-rag-build/index/kb-corpus}"
ROSTER_FILE="${ROSTER_FILE:-}"
DRY_RUN="${DRY_RUN:-}"

KB_PY=("${KB_PY:-python3}")
if ! "${KB_PY[@]}" -c 'import cryptography' 2>/dev/null; then
  command -v uv >/dev/null || { echo "ERROR: ${KB_PY[*]} lacks 'cryptography' and uv is not installed" >&2; exit 1; }
  KB_PY=(uv run --no-project --quiet --with 'cryptography>=42' python)
fi

# --- 0. inputs ---
[ -f "$KB_INDEX.f32" ] && [ -f "$KB_INDEX.json" ] || { echo "ERROR: $KB_INDEX.{f32,json} missing" >&2; exit 1; }
[ -n "$ROSTER_FILE" ] && [ -f "$ROSTER_FILE" ] || { echo "ERROR: set ROSTER_FILE=<path to the hashed uid_hash,level csv>" >&2; exit 1; }
read -r ROSTER_SUMMARY < <(awk -F, 'NR==1 && $1=="uid_hash" {next}
  $1 !~ /^[0-9a-f]{64}$/ || ($2!="bachelor" && $2!="master") {bad++; next} {n[$2]++}
  END {printf "bachelor=%d master=%d bad=%d\n", n["bachelor"], n["master"], bad+0}' "$ROSTER_FILE")
case "$ROSTER_SUMMARY" in *"bad=0") ;; *) echo "ERROR: roster file has malformed lines ($ROSTER_SUMMARY)" >&2; exit 1 ;; esac
echo "==> roster: $ROSTER_SUMMARY"
read -r KB_FINGERPRINT < <("${KB_PY[@]}" - "$KB_INDEX.json" <<'PY'
import hashlib, json, sys
p = sys.argv[1]; m = json.load(open(p))
print(f"{m.get('doc_id')}@{m.get('built_at')} {m['count']} chunks x {m['dims']} dims, "
      f"sidecar sha256 {hashlib.sha256(open(p, 'rb').read()).hexdigest()[:12]}")
PY
)
echo "==> index: $KB_FINGERPRINT"
if [ -z "${CORPUS_KEY:-}" ] && ! security find-generic-password -s statsbot-corpus-key -a statsbot >/dev/null 2>&1; then
  echo "ERROR: no corpus key in the Keychain (statsbot-corpus-key)" >&2; exit 1
fi

# --- 0b. the pod fetches the deploy script BY COMMIT, so that commit must be on GitHub ---
DEPLOY_REV="$(git rev-parse HEAD)"
if [ -z "$DRY_RUN" ]; then
  git diff --quiet HEAD -- "$DEPLOY_SCRIPT" "$BACKEND_DIR" \
    || { echo "ERROR: uncommitted changes in $DEPLOY_SCRIPT or $BACKEND_DIR — commit and push first" >&2; exit 1; }
  git fetch -q origin
  git branch -r --contains "$DEPLOY_REV" | grep -q . \
    || { echo "ERROR: HEAD ${DEPLOY_REV:0:7} is not on GitHub — push first" >&2; exit 1; }
fi
DEPLOY_SHA256="$(shasum -a 256 "$DEPLOY_SCRIPT" | awk '{print $1}')"
echo "==> deploy script pinned to ${DEPLOY_REV:0:7} (sha256 ${DEPLOY_SHA256:0:12}…)"

# --- 1. stage the backend ---
work="$(mktemp -d)"
if [ -n "$DRY_RUN" ]; then echo "==> DRY_RUN: work dir kept at $work"; else trap 'rm -rf "$work"' EXIT; fi
stage="$work/stage"
mkdir -p "$stage/backend"

# Same excludes as the pilot (see publish-rag-pilot.sh for why bootstrap/cache/*.php matters).
tar -cf - -C "$BACKEND_DIR" \
    --exclude='./vendor' --exclude='./node_modules' --exclude='./.env' --exclude='./.git' \
    --exclude='./storage/logs/*' --exclude='./storage/framework/cache/data/*' \
    --exclude='./storage/framework/sessions/*' --exclude='./storage/framework/views/*' \
    --exclude='./tools/kb/__pycache__' --exclude='./composer.phar' --exclude='./.phpunit.result.cache' \
    --exclude='./bootstrap/cache/*.php' --exclude='./resources/kb' --exclude='./storage/app/kb' \
    --exclude='./storage/app/roster' --exclude='./.venv-kb' --exclude='./tests' \
    . | tar -xf - -C "$stage/backend"

# The index and the roster, sealed under the stable names the pod expects (the name is bound
# into the ciphertext: a renamed file will not open).
mkdir -p "$work/plain" "$stage/backend/storage/app/kb" "$stage/backend/storage/app/roster"
cp "$KB_INDEX.f32" "$work/plain/kb-corpus.f32"
cp "$KB_INDEX.json" "$work/plain/kb-corpus.json"
cp "$ROSTER_FILE" "$work/plain/roster.csv"
"${KB_PY[@]}" "$BACKEND_DIR/tools/kb/seal.py" seal "$work/plain/kb-corpus.f32" "$work/plain/kb-corpus.json" \
    --out "$stage/backend/storage/app/kb" | sed 's/^/    /'
"${KB_PY[@]}" "$BACKEND_DIR/tools/kb/seal.py" seal "$work/plain/roster.csv" \
    --out "$stage/backend/storage/app/roster" | sed 's/^/    /'
rm -rf "$work/plain"

mkdir -p "$stage/backend/storage/framework/cache/data" "$stage/backend/storage/framework/sessions" \
         "$stage/backend/storage/framework/views" "$stage/backend/storage/logs" "$stage/backend/bootstrap/cache"

# --- 2. LEAK GUARD: no readable corpus file, no readable roster ---
leaks="$(find "$stage" -type f \( -name '*.f32' -o -name 'kb-*.json' -o -name 'chunks*.json' -o -iname '*.csv' \
    -o -iname '*.pdf' -o -iname '*.pptx' -o -iname '*.docx' -o -iname '*.xlsx' -o -iname '*.jasp' \) | sed "s#^$stage/##")"
[ -z "$leaks" ] || { echo "ERROR: LEAK GUARD — readable corpus/roster files in the stage:" >&2; echo "$leaks" | sed 's/^/    /' >&2; exit 1; }
"${KB_PY[@]}" - "$KB_INDEX.json" > "$work/canaries.txt" <<'PY'
import json, random, sys
chunks = json.load(open(sys.argv[1]))["chunks"]
rng = random.Random(len(chunks))
texts = [t for t in (" ".join(c["text"].split()) for c in chunks) if len(t) >= 80]
for t in rng.sample(texts, min(25, len(texts))):
    s = rng.randrange(0, len(t) - 50); print(t[s:s + 50])
PY
head -c 64 <(awk -F, 'NR>1 {print $1; exit}' "$ROSTER_FILE") >> "$work/canaries.txt"; echo >> "$work/canaries.txt"
if hits="$(grep -rlF -f "$work/canaries.txt" "$stage")"; then
  echo "ERROR: LEAK GUARD — course text or a roster hash found in:" >&2; echo "$hits" | sed "s#^$stage/#    #" >&2; exit 1
fi
echo "==> Leak guard passed"

tgz="$work/$ASSET"
COPYFILE_DISABLE=1 tar --no-mac-metadata -czf "$tgz" -C "$stage" . 2>/dev/null || tar -czf "$tgz" -C "$stage" .
sha="$(shasum -a 256 "$tgz" | awk '{print $1}')"
echo "$sha  $ASSET" > "$tgz.sha256"
echo "==> Packaged $ASSET — sha256: $sha ($(wc -c < "$tgz") bytes)"

if [ -n "$DRY_RUN" ]; then echo "==> DRY_RUN: not uploading. Tarball: $tgz"; exit 0; fi

# --- 3. publish ---
if ! gh release view "$TAG" --repo "$REPO" >/dev/null 2>&1; then
  gh release create "$TAG" --repo "$REPO" --title "RAG study backend for the live stack (moving tag)" \
     --notes "Backend for statsbot.univie.ac.at during the RAG study. Index and roster are encrypted." --prerelease
fi
gh release upload "$TAG" "$tgz" "$tgz.sha256" --repo "$REPO" --clobber
echo "==> Uploaded to release $TAG"

cat <<EOF

────────────────────────────────────────────────────────────────────────
Next, on the pod (VPN, $PODS_LIST → zid-webproject-… → Terminal):

 1. Once only, if the live .env has no ROSTER_KEY yet (copy it here with
    \`security find-generic-password -s statsbot-roster-key -w | pbcopy\`):

    read -rsp 'ROSTER_KEY: ' k && echo && printf 'ROSTER_KEY=%s\n' "\$k" >> /var/www/lehrprojekt-backend/.env && unset k

 2. Deploy (installs in phase OFF; never arms the study):

    curl -fsSL https://raw.githubusercontent.com/$REPO/$DEPLOY_REV/$DEPLOY_SCRIPT -o /tmp/study-live-deploy.sh && echo "$DEPLOY_SHA256  /tmp/study-live-deploy.sh" | sha256sum -c - && cp /tmp/study-live-deploy.sh /var/www/study-live-deploy.sh && chmod +x /var/www/study-live-deploy.sh && EXPECT=$sha bash /var/www/study-live-deploy.sh

    Expect: "index decrypted and checked: $KB_FINGERPRINT"
            roster import with $ROSTER_SUMMARY (bad=0 dropped)
────────────────────────────────────────────────────────────────────────
EOF
