"""Build individual Moodle plugin ZIPs and a service source ZIP; exclude credentials/caches."""
from pathlib import Path
import re
import zipfile

root = Path(__file__).resolve().parents[1]
dist = root / 'dist/courserag'
dist.mkdir(parents=True, exist_ok=True)
for directory, name in [('local/courserag', 'local_courserag'), ('local/aichat', 'local_aichat'),
                        ('services/courserag', 'courserag_service')]:
    base = root / directory
    plugin = base / 'version.php'
    version = re.search(r'\$plugin->version\s*=\s*(\d+)', plugin.read_text(encoding='utf-8-sig'))[1] if plugin.exists() else '0.1.1'
    output = dist / f'{name}-{version}.zip'
    with zipfile.ZipFile(output, 'w', zipfile.ZIP_DEFLATED) as archive:
        for file in sorted(base.rglob('*')):
            relative = file.relative_to(base)
            if not file.is_file() or any(p.startswith('.') or p == '__pycache__' or p.endswith('.egg-info')
                                        for p in relative.parts):
                # Include only explicitly safe dotfiles needed by Docker.
                if relative.as_posix() not in ['.env.example', '.dockerignore']:
                    continue
            if 'data' in relative.parts or file.suffix in ['.pyc', '.sqlite', '.log']:
                continue
            archive.write(file, str(Path(base.name) / relative))
    print(output)
