#!/usr/bin/env bash
# run.sh <panel> [own]: all tests on a test panel of this computer, with a pretended game server of their own that goes away again.
cd "$(dirname "$0")/.."; export MSYS_NO_PATHCONV=1; [ -n "$1" ] || { echo "usage: run.sh <panel>"; exit 2; }; box=$1-panel-1; bad=0
src=$(docker exec "$box" mktemp -d /tmp/saves-src.XXXXXX) || exit 2; p="timeout ${LIMIT:-900} php $src/tests"  # LIMIT=2400 on a busy machine: the audit moves 20,000 files
tar --exclude=./node_modules --exclude=./.git --exclude=./dist --exclude=./art --exclude=./.dev --exclude='./*.byp' -cf - . | docker exec -i "$box" tar -C "$src" -xf - || exit 2
# "own" as the second word: the code of this folder is tested inside the test processes, not the installed one.
own=""; [ "$2" = own ] && own="-e SAVEX=$src"
trap 'docker exec "$box" $p/bench.php down || echo "The pretended server is still there"' EXIT
docker exec $own "$box" $p/units.php || bad=1
docker exec "$box" $p/bench.php up || { echo "NOT RUN: no pretended server"; exit 1; }
for t in zone whole run ask audit tshock; do echo "== $t"; docker exec $own "$box" $p/$t.php || bad=1; done
exit $bad
