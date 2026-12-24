// Who has the page, by the start line. Run: node tests/visible.mjs
import { showsSaves } from '../src/visible.ts';

let wrong = 0;
const is = (name, want, got) => want !== got && (wrong++, console.log(`WRONG ${name}: wanted ${want}, got ${got}`));
is('the owner of a Java server with a game of their own', true, showsSaves('java -jar MyGame.jar', true));
is('the owner of a Python server', true, showsSaves('python /game.py', true));
is('somebody else on a web server', false, showsSaves('nginx -g daemon', false));
is('somebody else on a game server', true, showsSaves('./valheim_server.x86_64', false));
console.log(`visible: 4 looked at, ${wrong} wrong`);
process.exit(wrong ? 1 : 0);
