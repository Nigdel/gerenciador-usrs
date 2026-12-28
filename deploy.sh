#!/usr/bin/env bash
# Despliegue a produccion (10.1.2.227, stack docker-compose.prod.yml) en un comando:
#   ./deploy.sh            despliega el HEAD local commiteado
#   ./deploy.sh --dry-run  solo preflight + chequeo de sintaxis, no toca el host
#
# - Exige working tree limpio (trackeado) y token de ZapSign en src/.env local.
# - Nunca sobrescribe los .env del host: solo mergea las claves ZAPSIGN_*.
# - Backup (dump BD prod + .env + composes) e imagenes etiquetadas antes de tocar nada.
# - El despliegue corre en el host con nohup: si la VPN se corta, sigue solo.
# - Al final verifica: conteos de cuentas identicos, sin migraciones pendientes,
#   subsistemas descifrados, zapsign:sync programado y HTTP 200 en el 8085.
set -uo pipefail
cd "$(dirname "$0")"

HOST="nigdel@10.1.2.227"
DRY=0
[ "${1:-}" = "--dry-run" ] && DRY=1

SHA=$(git rev-parse --short HEAD) || exit 1
RUN_ID="$(date +%Y%m%d%H%M%S)-$SHA"

# --- Script remoto (se genera tal cual; las variables $ se evaluan alla) ---
generate_remote_script() {
cat > "$1" <<'REMOTE_EOF'
#!/usr/bin/env bash
set -uo pipefail
cd ~/gerenciador-usrs || exit 1
SHA=$1; RUN_ID=$2
LOG=~/backups/deploy-$RUN_ID.log
exec >>"$LOG" 2>&1
OK=~/backups/deploy-$RUN_ID-OK; ERR=~/backups/deploy-$RUN_ID-FALLO
rm -f "$OK" "$ERR"
echo "=== DEPLOY $RUN_ID inicio: $(date -Iseconds) ==="
fail() { echo "!!! FALLO en paso: $1 ($(date -Iseconds))"; touch "$ERR"; exit 1; }

BK=~/backups/pre-$RUN_ID; mkdir -p "$BK"

COUNTS=/tmp/counts-in.$$.sh
cat > "$COUNTS" <<'SQL_EOF'
#!/bin/sh
mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -N "$MYSQL_DATABASE" -e "
SELECT CONCAT('gestor_users=', COUNT(*)) FROM gestor_users;
SELECT CONCAT('cuentas_total=', COUNT(*)) FROM user_subsystem_accounts;
SELECT CONCAT('users=', COUNT(*)) FROM users;
SELECT CONCAT('tokens=', COUNT(*)) FROM personal_access_tokens;
SELECT CONCAT('cuentas_', s.slug, '=', COUNT(*)) FROM user_subsystem_accounts a JOIN subsystems s ON s.id=a.subsystem_id GROUP BY s.slug ORDER BY s.slug;
SELECT CONCAT('con_external_id=', COUNT(*)) FROM user_subsystem_accounts WHERE external_account_id IS NOT NULL;
" 2>/dev/null
SQL_EOF
counts() { docker exec -i "$1" sh -s < "$COUNTS"; }
PROD_MYSQL=gerenciador-usrs-prod-mysql-1
DEV_MYSQL=gerenciador-usrs-mysql
CORE='^(gestor_users|cuentas_total|users|tokens|cuentas_|con_external_id)='

# 1) Backup previo
cp -p .env src/.env docker-compose.yml docker-compose.prod.yml "$BK/" 2>/dev/null || true
git diff > "$BK/host-dirty.patch" 2>/dev/null || true
git status --short > "$BK/host-status.txt" 2>/dev/null || true
docker exec "$PROD_MYSQL" sh -c 'mysqldump -uroot -p"$MYSQL_ROOT_PASSWORD" --single-transaction --routines --triggers "$MYSQL_DATABASE"' | gzip > "$BK/prod.sql.gz" || fail "dump prod"
gzip -t "$BK/prod.sql.gz" || fail "dump prod corrupto"
if docker inspect -f '{{.State.Running}}' "$DEV_MYSQL" 2>/dev/null | grep -q true; then
  docker exec "$DEV_MYSQL" sh -c 'mysqldump -uroot -p"$MYSQL_ROOT_PASSWORD" --single-transaction --routines --triggers "$MYSQL_DATABASE"' | gzip > "$BK/dev.sql.gz" || echo "WARN dump dev fallo (sigue)"
  gzip -t "$BK/dev.sql.gz" 2>/dev/null || echo "WARN dump dev corrupto (sigue)"
fi
docker tag gerenciador-usrs-prod-app:latest "gerenciador-usrs-prod-app:pre-$SHA" 2>/dev/null || true
docker tag gerenciador-usrs-prod-web:latest "gerenciador-usrs-prod-web:pre-$SHA" 2>/dev/null || true
counts "$PROD_MYSQL" > "$BK/counts-prod-antes.txt" || fail "conteos antes"
echo "BACKUP OK en $BK"; cat "$BK/counts-prod-antes.txt"

# 2) Codigo nuevo (checkout; prod sigue sirviendo desde su imagen horneada)
docker stop gerenciador-usrs-app gerenciador-usrs-queue gerenciador-usrs-scheduler 2>/dev/null || true
git fetch -q "/tmp/deploy-$SHA.bundle" HEAD || fail "git fetch bundle"
git checkout -f FETCH_HEAD || fail "git checkout"
echo "CODIGO: $(git log --oneline -1)"

# Codec del host: el compose dev no puede publicar el 8085 (es de prod)
python3 - <<'PY'
p = 'docker-compose.yml'
s = open(p).read().replace('    ports:\n      - "8085:80"\n', '')
open(p, 'w').write(s)
print("tweak host dev-compose aplicado")
PY

# 3) ZapSign: merge en src/.env y en el .env raiz (prod lo recibe por env_file)
python3 - <<'PY'
keys = [l.rstrip('\n') for l in open('/tmp/zapsign-keys.env') if l.startswith('ZAPSIGN_')]
for p in ['src/.env', '.env']:
    out = []
    for ln in (l.rstrip('\n') for l in open(p)):
        if ln.startswith('ZAPSIGN_'):
            continue
        i = ln.find('ZAPSIGN_ENV=')
        if i > 0:
            out += [ln[:i], ln[i:]]
        else:
            out.append(ln)
    open(p, 'w').write('\n'.join(out + keys) + '\n')
print("zapsign merge:", [k.split('=')[0] for k in keys])
PY
rm -f /tmp/zapsign-keys.env
grep -q '^ZAPSIGN_TOKEN=.\+.' src/.env || fail "zapsign token en src/.env"
grep -q '^ZAPSIGN_TOKEN=.\+.' .env || fail "zapsign token en .env raiz"
echo "ZAPSIGN OK (env=$(grep '^ZAPSIGN_ENV=' src/.env | cut -d= -f2))"

# 4) Build prod con el stack viejo todavia sirviendo
docker compose -f docker-compose.prod.yml build app nginx || fail "prod build"
echo "BUILD OK $(date -Iseconds)"

# 5) Corte breve: conteo de corte, parada, migracion, arranque
counts "$PROD_MYSQL" > "$BK/counts-prod-corte.txt" || fail "conteos corte"
docker compose -f docker-compose.prod.yml stop app queue scheduler nginx || fail "prod stop"
docker compose -f docker-compose.prod.yml up -d mysql app || fail "prod up mysql+app"
docker compose -f docker-compose.prod.yml exec -T app php artisan migrate --force --no-interaction || fail "prod migrate"
docker compose -f docker-compose.prod.yml up -d || fail "prod up"
sleep 5
docker compose -f docker-compose.prod.yml exec -T app php artisan queue:restart || true
echo "UP OK $(date -Iseconds)"

# 6) Verificacion
counts "$PROD_MYSQL" > "$BK/counts-prod-despues.txt" || fail "conteos despues"
diff <(grep -E "$CORE" "$BK/counts-prod-corte.txt") <(grep -E "$CORE" "$BK/counts-prod-despues.txt") > "$BK/counts-diff.txt" && echo "CONTEOS IDENTICOS" || fail "conteos difieren (ver $BK/counts-diff.txt)"
docker compose -f docker-compose.prod.yml exec -T app php artisan migrate:status --no-interaction > /tmp/migrate-status.txt 2>&1
[ "$(grep -c '\[ \]' /tmp/migrate-status.txt)" = "0" ] || fail "migraciones pendientes"
# Recién arrancado, el primer schedule:list puede venir vacío mientras
# artisan termina de preparar el contenedor: reintentar antes de fallar.
SCHEDULE_OK=0
for i in 1 2 3 4 5 6; do
  if docker compose -f docker-compose.prod.yml exec -T app php artisan schedule:list 2>/dev/null | grep -q 'zapsign:sync'; then SCHEDULE_OK=1; break; fi
  sleep 5
done
[ "$SCHEDULE_OK" = "1" ] || fail "zapsign:sync no programado"
DESC=$(docker compose -f docker-compose.prod.yml exec -T app php artisan tinker --execute 'echo \App\Models\Subsystem::all()->filter(fn($s)=>!empty($s->api_config))->count()."/".\App\Models\Subsystem::count();' 2>/dev/null | tail -1)
echo "subsistemas descifrados: $DESC"
[ "$DESC" != "/0" ] && [ -n "$DESC" ] || fail "subsistemas no descifran"
HTTP=000
for i in 1 2 3 4 5 6 7 8 9 10 11 12; do
  HTTP=$(curl -s -o /dev/null -w '%{http_code}' http://localhost:8085/ || echo 000)
  [ "$HTTP" = "200" ] && break
  sleep 5
done
[ "$HTTP" = "200" ] || fail "HTTP 8085 = $HTTP"
docker compose -f docker-compose.prod.yml ps
echo "=== DEPLOY $RUN_ID FIN OK: $(date -Iseconds) ==="
touch "$OK"
REMOTE_EOF
}

# --- Preflight local ---
if git diff --quiet && git diff --cached --quiet; then :; else
  echo "ERROR: working tree con cambios trackeados sin commitear. Commitea o stash primero." >&2; exit 1
fi
grep -q '^ZAPSIGN_TOKEN=.\+.' src/.env || { echo "ERROR: ZAPSIGN_TOKEN no esta en src/.env local." >&2; exit 1; }

TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT
generate_remote_script "$TMP/deploy-remote.sh"
bash -n "$TMP/deploy-remote.sh" || { echo "ERROR: sintaxis del script remoto." >&2; exit 1; }
bash -n "$0" || { echo "ERROR: sintaxis de deploy.sh." >&2; exit 1; }
git bundle create "$TMP/deploy-$SHA.bundle" HEAD >/dev/null 2>&1 || { echo "ERROR: creando bundle." >&2; exit 1; }
grep -E '^ZAPSIGN_' src/.env > "$TMP/zapsign-keys.env" && chmod 600 "$TMP/zapsign-keys.env"

echo "Destino: $HOST  |  Commit: $SHA  |  Run: $RUN_ID"
if [ "$DRY" = "1" ]; then
  ssh -o ConnectTimeout=10 "$HOST" true 2>/dev/null && echo "SSH: alcanzable" || echo "SSH: NO alcanzable ahora (revisar VPN)"
  echo "DRY-RUN OK: bundle ($(du -h "$TMP/deploy-$SHA.bundle" | cut -f1)), scripts validados. No se toco el host."
  exit 0
fi

scp -q "$TMP/deploy-$SHA.bundle" "$TMP/zapsign-keys.env" "$TMP/deploy-remote.sh" "$HOST:/tmp/" || { echo "ERROR: scp al host (revisar VPN)." >&2; exit 1; }
ssh -o ConnectTimeout=15 "$HOST" "setsid nohup bash /tmp/deploy-remote.sh $SHA $RUN_ID >/dev/null 2>&1 </dev/null & echo STARTED" || { echo "ERROR: lanzando en el host." >&2; exit 1; }
echo "Despliegue lanzado en el host (log: ~/backups/deploy-$RUN_ID.log). Esperando..."

# --- Polling (tolera caidas de VPN: reintenta) ---
for i in $(seq 1 180); do
  sleep 20
  ESTADO=$(ssh -o ConnectTimeout=10 "$HOST" "
    if [ -f ~/backups/deploy-$RUN_ID-OK ]; then echo OK
    elif [ -f ~/backups/deploy-$RUN_ID-FALLO ]; then echo FALLO
    else echo RUNNING; tail -2 ~/backups/deploy-$RUN_ID.log 2>/dev/null | head -1
    fi" 2>/dev/null) || ESTADO="SSH_CORTADO"
  case "$ESTADO" in
    OK*)
      echo "=== DESPLIEGUE OK ==="
      ssh -o ConnectTimeout=10 "$HOST" "grep -E 'CONTEOS|subsistemas descifrados|FIN OK|HTTP|gestor_users=|cuentas_total=' ~/backups/deploy-$RUN_ID.log | tail -12; echo ---; ls ~/backups/pre-$RUN_ID/" 2>/dev/null || true
      exit 0 ;;
    FALLO*)
      echo "=== DESPLIEGUE FALLO ===" >&2
      ssh -o ConnectTimeout=10 "$HOST" "tail -40 ~/backups/deploy-$RUN_ID.log" 2>/dev/null || true
      echo "Log completo: $HOST:~/backups/deploy-$RUN_ID.log" >&2
      exit 1 ;;
    RUNNING*)
      [ $((i % 6)) = 0 ] && echo "  ...$ESTADO"
      ;;
    *)
      [ $((i % 6)) = 0 ] && echo "  ...(sin conexion, reintentando; el despliegue sigue en el host)"
      ;;
  esac
done
echo "ERROR: timeout de 60 min esperando. Revisar $HOST:~/backups/deploy-$RUN_ID.log" >&2
exit 1
