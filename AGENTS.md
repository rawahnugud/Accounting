Read and apply .agents/skills/ponytail/SKILL.md for coding and .agents/skills/caveman/SKILL.md for chat updates by default. User instructions take priority.

After merging any pull request, give the owner the live update command for the cPanel server:

```bash
cd "$HOME/apps/accounting-php81" && export PATH="/opt/alt/php81/usr/bin:$PATH" && bash scripts/update.sh
```
