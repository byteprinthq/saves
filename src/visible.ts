// Minecraft has Worlds; web servers and bots keep no save of a game. Mindustry is a jar, but it does.
const other = /(^|[\s/])(java\s(?!.*server-release\.jar)|bedrock_server|node|npm|python3?|bun|deno|nginx|php)([\s;&]|$)/i;

/** The owner and administrators can describe a game of their own, so they have the page on every server; others only where saves are likely. */
export const showsSaves = (invocation: string, mayDescribe: boolean): boolean => mayDescribe || !other.test(invocation);
