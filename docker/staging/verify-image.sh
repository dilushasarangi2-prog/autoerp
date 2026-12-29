#!/usr/bin/env bash
# Manual disposable runner only. No registry push, artifact upload or Render/Supabase calls.
set -euo pipefail
revision="$(git rev-parse HEAD)"
expected="${GITHUB_SHA:-${REVIEWED_SHA:-}}"
test "$revision" = "$expected"
test "$(git branch --show-current)" = phase7-render-gateb-stage || test "${GITHUB_REF:-}" = refs/heads/phase7-render-gateb-stage
test -z "$(git status --porcelain)"
image="gateb-verify:$(git rev-parse HEAD)"
docker build --pull --file Dockerfile --tag "$image" .
docker image inspect --format '{{.Id}}' "$image"
run=(docker run --rm --network none --security-opt no-new-privileges --memory 512m --pids-limit 96)
# The real staging entrypoint must reject missing configuration, even if no DB is reachable.
set +e
timeout 20s "${run[@]}" -e AUTOERP_RENDER_STAGE=probe "$image" >/dev/null 2>&1
code=$?
set -e
test "$code" = 1

MSYS_NO_PATHCONV=1 "${run[@]}" --mount "type=bind,source=$(cygpath -m "$PWD/render.staging.yaml"),target=/var/www/html/render.staging.yaml,readonly" \
    --mount "type=bind,source=$(cygpath -m "$PWD/docker/staging/Test.php"),target=/var/www/html/docker/staging/Test.php,readonly" \
    --entrypoint php "$image" docker/staging/Test.php

# Exercise the shipped Nginx boundary with a synthetic one-use basic-auth account.
# No network, public ports, external credentials or positive database response.
"${run[@]}" -i --tmpfs /run --entrypoint /bin/sh "$image" -s <<'INSIDE'
set -eu
test ! -e .env
test ! -e .git
test ! -e storage/app/private/phase7-gate-a.json
test ! -e docker/staging/PrepareRole.sql
test -z "$(find . -type f \( -name '*.aeb' -o -name '*.dpapi' -o -name '*.key' -o -name '*.sql' -o -name '*.7z' \) -print -quit)"
php -r 'exit(extension_loaded("pdo_pgsql") && extension_loaded("pdo_mysql") ? 0 : 1);'
php-fpm -t
php -r '$p=bin2hex(random_bytes(24));file_put_contents("/run/fixture",$p);file_put_contents("/run/staging.htpasswd","fixture:".password_hash($p,PASSWORD_BCRYPT).PHP_EOL);'
chmod 600 /run/fixture
chown root:www-data /run/staging.htpasswd
chmod 640 /run/staging.htpasswd
export PORT=8080
envsubst '${PORT}' < docker/staging/nginx.conf.template > /etc/nginx/conf.d/default.conf
nginx -t
php-fpm -D
nginx
php <<'PHP'
<?php
function expectStatus($path,$expected,$method='GET',$auth=false){
    $h=$auth?'Authorization: Basic '.base64_encode('fixture:'.file_get_contents('/run/fixture')):'';
    $ctx=stream_context_create(['http'=>['method'=>$method,'ignore_errors'=>true,'follow_location'=>0,'timeout'=>4,'header'=>$h]]);
    $body=@file_get_contents('http://127.0.0.1:8080'.$path,false,$ctx);
    $code=(int)explode(' ',$http_response_header[0]??'HTTP 0')[1];
    if($code!==$expected || ($auth && trim((string)$body)!=='Unavailable')){
        fwrite(STDERR,"Unexpected response for $path ($code)\n");
        exit(1);
    }
}
expectStatus('/up',204);
expectStatus('/stage-check',401);
expectStatus('/stage-check',405,'POST');
expectStatus('/stage-check?x=1',400);
expectStatus('/stage-check',503,'GET',true);
foreach(['/','/.env','/api','/login','/index.php','/docker/staging/check.php'] as $path)expectStatus($path,404);
echo "Image boundary checks passed\n";
PHP
INSIDE
