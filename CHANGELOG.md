# Changelog

## 1.0.4

- An archive of the whole server is made again when another extension keeps a closed folder there too, such as Trash or Switch Game; it was refused before

## 1.0.3

- A Rust, ARK or Project Zomboid server showed a link to tools that are not installed; now the link stands only when they are there
- With the extension Factorio installed, a Factorio server has a link to its page; what Factorio keeps in .factorio is never taken for a save
- The README says which tables stay when it is removed, and how to delete them
- The heading Terraria and tModLoader is now in your language

## 1.0.2

- Every page of the panel starts faster: the addresses of Saves are only read when somebody asks for them

## 1.0.1

- Terraria with TShock: worlds in the folder of the server are found, copied, renamed and deleted
- The sentence about the closed folder is in the language of the person

## 1.0.0

- Saves of thirteen games, and games you describe yourself
- Switch, new, copy, rename, download, upload, delete, wipe in degrees
- Safety copies that come back with one press
- Wipes by plan with warnings in the game
- Seven languages
- Folders with very many files no longer run the panel out of memory, and copying them takes minutes, not hours
- Links in any archive are refused; a node that goes away is waited for, and no half copy is listed
- A new owner does not see what the one before deleted; a planned wipe locks the page only five minutes before
- Work in the background no longer lets the memory of the panel's queue grow from hour to hour
- A copy or import that stopped half way never takes files it did not make; what cannot be told apart is kept and shown
- An archive with too many files says so in words
- Cancel while the game shuts down waits until it is off and starts it again
- Nothing is renamed or removed while a server is transferred, reinstalled or restored
- Bringing a save back keeps to the limit of Plans
- Wipe plans keep to their hour on panels that do not run in UTC
