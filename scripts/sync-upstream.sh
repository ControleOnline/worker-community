#!/bin/bash
# Traz a api-community para este fork. Uso, numa branch de task criada a partir de origin/<base>:
#   bash scripts/sync-upstream.sh master|dev
# Faz o merge e o commit local; nunca faz push (abrir PR depois).
#
# O histórico daqui é o da api-community sem as pastas do Postman, que têm tokens antigos e são recusadas
# pelo push protection do GitHub. Por isso o script reescreve o upstream com o mesmo filtro antes do merge.
# O filtro é determinístico (mesmos SHAs). Normalmente só reescreve os commits novos, a partir do par
# gravado em scripts/upstream-base; se isso não bastar, reescreve o histórico inteiro (~25 min).
# Testes: SYNC_UPSTREAM_URL troca a origem; SYNC_UPSTREAM_REF=<ref já filtrada> pula fetch e filtro.
set -euo pipefail

UPSTREAM=${SYNC_UPSTREAM_URL:-https://github.com/ControleOnline/api-community.git}
STATE=scripts/upstream-base
HISTORY_DROP="postman .postman"
# Arquivos deste fork: no merge vale sempre a versão daqui.
KEEP='^(README\.md|AGENTS\.md|docs/workers\.md|scripts/sync-upstream\.sh|scripts/upstream-base|\.github/workflows/worker-deploy\.yml|src/Command/WebhooksFirestoreConsumeCommand\.php|src/Service/FirestoreWebhookConsumer\.php|tests/Service/FirestoreWebhookConsumerTest\.php)$'
# Arquivos da api-community que não existem aqui.
DROP='^(\.github/DEPLOY\.md|public/index\.php|public/\.htaccess|tests/Service/DeployShellControlFlowTest\.php)$'
# Lista fechada de workflows. O repositório enxerga os segredos da organização: qualquer workflow novo
# da api-community (deploy, chaves) é removido.
WORKFLOWS='^\.github/workflows/(integration-source-gate|pull-request-checks|worker-deploy)\.yml$'
# Módulos fora do worker.
DROP_PACKAGES='ead|health|report|spc-sdk|smoke-tests-playground'

cd "$(git rev-parse --show-toplevel)"
base=${1:?informe master ou dev}
case "$base" in master | dev) ;; *) echo "base deve ser master ou dev" >&2; exit 1 ;; esac
current=$(git symbolic-ref --short HEAD)
case "$current" in master | dev | staging) echo "rode numa branch de task, não em $current" >&2; exit 1 ;; esac
[ -z "$(git status --porcelain --untracked-files=no)" ] || { echo "há mudanças não commitadas" >&2; exit 1; }

filter_history() { # argumentos extras do filter-branch e, por último, o intervalo
  FILTER_BRANCH_SQUELCH_WARNING=1 git filter-branch -f \
    --index-filter "git rm -r -q --cached --ignore-unmatch $HISTORY_DROP" --prune-empty "$@" >/dev/null
}

ref=${SYNC_UPSTREAM_REF:-}
tip=
if [ -z "$ref" ]; then
  ref=refs/heads/upstream-filtered-$base
  git fetch -q --no-tags --no-recurse-submodules "$UPSTREAM" "+refs/heads/$base:$ref"
  tip=$(git rev-parse "$ref")
  read -r raw filtered < <(grep -v '^#' "$STATE")
  if [ "$tip" = "$raw" ]; then echo "já está em dia"; exit 0; fi
  full=1
  if git merge-base --is-ancestor "$raw" "$tip"; then
    new=$(git rev-list --count "$raw..$tip")
    filter_history --parent-filter "sed s/$raw/$filtered/g" -- "$raw..$ref"
    # Commit antigo fora do intervalo ficaria sem filtro: aparece como commits a mais.
    if git merge-base --is-ancestor "$filtered" "$ref" && [ "$(git rev-list --count "$filtered..$ref")" -le "$new" ]; then
      full=0
    else
      git update-ref "$ref" "$tip"
    fi
  fi
  if [ "$full" = 1 ]; then
    echo "reescrevendo o histórico inteiro (demora)"
    filter_history -- "$ref"
  fi
fi
git merge-base HEAD "$ref" >/dev/null || { echo "sem histórico em comum com $ref" >&2; exit 1; }
if git merge-base --is-ancestor "$ref" HEAD; then echo "já está em dia"; exit 0; fi

# Sem detecção de rename: arquivo removido aqui e renomeado lá não pode voltar escondido.
git merge --no-ff --no-commit -X no-renames "$ref" || true
git rev-parse -q --verify MERGE_HEAD >/dev/null || { echo "o merge não começou" >&2; exit 1; }

# composer.json: o do upstream menos os módulos removidos (as versões mudam a cada release).
git show "$ref:composer.json" | grep -Ev "^ *\"controleonline/($DROP_PACKAGES)\":" >composer.json
php -r 'json_decode(file_get_contents("composer.json"), false, 512, JSON_THROW_ON_ERROR);'
git add composer.json

{ git ls-files | grep -E "$DROP" || true
  git ls-files '.github/workflows' | grep -Ev "$WORKFLOWS" || true
} | sort -u | while IFS= read -r file; do
  git rm -q -f -- "$file"
done
git ls-files | grep -E "$KEEP" | sort -u | while IFS= read -r file; do
  if git cat-file -e "HEAD:$file" 2>/dev/null; then git checkout -q HEAD -- "$file"; fi
done

if [ -n "$(git diff --name-only --diff-filter=U)" ]; then
  echo "CONFLITOS (resolver, git add e git commit):" >&2
  git diff --name-only --diff-filter=U >&2
  exit 1
fi
if grep -rnE "controleonline/($DROP_PACKAGES)/|SmokeTestsPlaygroundBundle" config composer.json; then
  echo "o upstream voltou a citar um módulo removido: ajustar antes de commitar" >&2
  exit 1
fi
if [ -n "$tip" ] && [ "$base" = master ]; then
  { grep '^#' "$STATE"; echo "$tip $(git rev-parse "$ref")"; } >"$STATE.new"
  mv "$STATE.new" "$STATE"
  git add "$STATE"
fi
git commit -q -m "sync: merge api-community $base"
echo "Merge commitado em $current. Conferir 'git diff HEAD^1', rodar os testes, push e PR para dev."
