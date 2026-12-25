"""python tests/removal.py: the lines in the README that delete our tables by hand name every table and forget every migration.
A migration that stays on the list is not run again, and a new install would be without what it adds."""
import glob
import os
import re

root = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
read = lambda path: open(path, encoding='utf-8').read()
readme = read(os.path.join(root, 'README.md'))
files = glob.glob(os.path.join(root, 'database', 'migrations', '*.php'))
made = {table for path in files for table in re.findall(r"Schema::create\('(\w+)'", read(path))}
dropped = {table.strip() for found in re.findall(r'DROP TABLE ([\w, ]+);', readme) for table in found.split(',')}
assert dropped == made, f'DROP TABLE names {sorted(dropped)}, the migrations make {sorted(made)}'
likes = [''.join('.*' if sign == '%' else '.' if sign == '_' else re.escape(sign) for sign in like)
         for like in re.findall(r"DELETE FROM migrations WHERE migration LIKE '([^']+)'", readme)]
stay = [name for name in (os.path.basename(path)[:-4] for path in files) if not any(re.fullmatch(like, name) for like in likes)]
assert not stay, f'still counted as run after the DELETE line: {stay}'
print(f'removal: {len(made)} tables and {len(files)} migrations, fine')
