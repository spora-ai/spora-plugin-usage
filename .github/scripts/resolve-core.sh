#!/usr/bin/env bash
#
# Resolve spora-ai/spora-core for the suite.
#
# Usage speech metering requires `SpeechSubject` from the Core speech
# metering change. Until that change is on `main`, resolve the verified
# feature commit below. The fallback automatically retires once the main
# probe finds `SpeechSubject`; after that this script resolves main alone.
#
# The check is a shallow clone of the candidate, not the installed
# package. A clone is not rate-limited the way the API is — and the API
# is shared by every runner on the pool, so an unauthenticated composer
# can be refused a rate limit that has nothing to do with this branch.
set -euo pipefail

cd "$(dirname "$0")/../.."

SPEECH_CORE_COMMIT='afe7566a09f8ba6c506e04bcd57f67b8d52dc720'
CORE_REPO='https://github.com/spora-ai/spora-core.git'

ref=main
probe=$(mktemp -d)
trap 'rm -rf "$probe"' EXIT

if ! git clone --depth 1 --quiet --branch main "$CORE_REPO" "$probe/main" 2>/dev/null \
    || [ ! -f "$probe/main/app/Metering/SpeechSubject.php" ] \
    || ! grep -q 'operationId' "$probe/main/app/Metering/SpeechSubject.php"; then
    ref="$SPEECH_CORE_COMMIT"
fi

echo "Resolving spora-ai/spora-core at ${ref}."

if [ "$ref" = main ]; then
    composer require --no-update --no-interaction 'spora-ai/spora-core:dev-main'
else
    composer require --no-update --no-interaction "spora-ai/spora-core:dev-main#${ref}"
fi
composer update spora-ai/spora-core --with-all-dependencies --no-interaction --prefer-dist
