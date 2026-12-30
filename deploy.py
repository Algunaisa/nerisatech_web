"""
Publica el sitio nerisatech.com en Hostinger por FTP.

El sitio en produccion vive en:
    domains/nerisatech.com/public_html

Los archivos publicados viven en:
    Archivos_web/

Uso:
    python deploy.py compare                 # compara local vs servidor (no sube nada)
    python deploy.py upload-all              # sube solo los archivos que cambiaron
    python deploy.py upload index.html checador/index.html   # sube archivos especificos

Credenciales: se leen de server/.env (FTP_HOST, FTP_USER, FTP_PASS).
Opcional: FTP_DIR_SITE para cambiar la carpeta remota.

El script NUNCA borra archivos del servidor: solo sube/actualiza lo del repo.
"""

import hashlib
import os
import sys
from ftplib import FTP
from io import BytesIO
from pathlib import Path, PurePosixPath

REPO = Path(__file__).resolve().parent
WEB_DIR = REPO / "Archivos_web"
ENV_PATH = REPO / "server" / ".env"
REMOTE_DIR_DEFAULT = "domains/nerisatech.com/public_html"

# Carpetas dentro de Archivos_web que no se publican.
SKIP_DIRS = {".deep-copilot", "node_modules", "__pycache__"}
# Archivos dentro de Archivos_web que no se publican.
SKIP_FILES = {".DS_Store", "Thumbs.db", "config.local.php"}
# Borradores que se conservan solo en el repo y datos generados en el servidor.
SKIP_PREFIXES = ("isa/portafolio/_noTocar/", "admin/data/analytics/")
# Archivos cuya version del servidor es mas nueva que la del repo.
# Se pueden subir con "upload <archivo>" de forma explicita, pero no con upload-all.
PROTECTED = {"QRGames/index.html"}

WEB_EXT = {
    ".html", ".htm", ".css", ".js", ".json", ".php", ".svg", ".png", ".jpg", ".jpeg",
    ".webp", ".gif", ".ico", ".pdf", ".txt", ".xml", ".webmanifest",
    ".mp4", ".webm",
}


def load_env() -> dict:
    env = {}
    if not ENV_PATH.exists():
        sys.exit(f"No existe {ENV_PATH}. Crea server/.env con FTP_HOST, FTP_USER y FTP_PASS.")
    for line in ENV_PATH.read_text(encoding="utf-8").splitlines():
        line = line.strip()
        if line and not line.startswith("#") and "=" in line:
            k, v = line.split("=", 1)
            env[k.strip()] = v.strip()
    return env


def connect(env: dict) -> FTP:
    host = env.get("FTP_HOST", "").replace("ftp://", "").replace("http://", "")
    user = env.get("FTP_USER", "")
    password = env.get("FTP_PASS", "")
    if not all([host, user, password]):
        sys.exit("Faltan FTP_HOST, FTP_USER o FTP_PASS en server/.env")
    ftp = FTP(host, user, password, timeout=60)
    ftp.encoding = "utf-8"
    return ftp


def site_files() -> dict:
    """Devuelve {ruta_relativa_posix: Path local} de lo que se publica."""
    if not WEB_DIR.is_dir():
        sys.exit(f"No existe la carpeta de publicacion: {WEB_DIR}")
    files = {}
    for path in WEB_DIR.rglob("*"):
        if not path.is_file():
            continue
        rel = path.relative_to(WEB_DIR).as_posix()
        if any(part in SKIP_DIRS for part in rel.split("/")):
            continue
        if path.name in SKIP_FILES:
            continue
        if path.suffix.lower() not in WEB_EXT and path.name != ".htaccess":
            continue
        if rel.startswith(SKIP_PREFIXES):
            continue
        files[rel] = path
    return files


def sha(data: bytes) -> str:
    return hashlib.sha256(data).hexdigest()


def remote_bytes(ftp: FTP, remote_dir: str, rel: str) -> bytes | None:
    buf = BytesIO()
    try:
        ftp.retrbinary(f"RETR {remote_dir}/{rel}", buf.write)
        return buf.getvalue()
    except Exception:
        return None


def ensure_remote_dir(ftp: FTP, remote_dir: str, rel_parent: str) -> None:
    current = remote_dir
    for part in [p for p in rel_parent.split("/") if p]:
        current = f"{current}/{part}"
        try:
            ftp.mkd(current)
        except Exception:
            pass  # ya existe


def compare(ftp: FTP, remote_dir: str, files: dict) -> list[tuple[str, str]]:
    pending = []
    for rel, path in sorted(files.items()):
        local = path.read_bytes()
        remote = remote_bytes(ftp, remote_dir, rel)
        if remote is None:
            pending.append((rel, "nuevo (no existe en el servidor)"))
        elif sha(local) != sha(remote):
            if rel in PROTECTED:
                pending.append((rel, "PROTEGIDO: el servidor tiene una version mas nueva"))
            else:
                pending.append((rel, f"diferente (local {len(local)}B / server {len(remote)}B)"))
    return pending


def upload(ftp: FTP, remote_dir: str, rel: str, path: Path) -> None:
    ensure_remote_dir(ftp, remote_dir, PurePosixPath(rel).parent.as_posix())
    with open(path, "rb") as fh:
        ftp.storbinary(f"STOR {remote_dir}/{rel}", fh)


def main() -> None:
    action = sys.argv[1] if len(sys.argv) > 1 else "compare"
    env = load_env()
    remote_dir = env.get("FTP_DIR_SITE", REMOTE_DIR_DEFAULT).strip("/")
    files = site_files()

    ftp = connect(env)
    try:
        if action == "compare":
            pending = compare(ftp, remote_dir, files)
            if not pending:
                print("Todo igual: no hay cambios pendientes de subir.")
            else:
                print(f"Cambios pendientes ({len(pending)}):")
                for rel, why in pending:
                    print(f"  M  {rel}  ({why})")
            print(f"\nArchivos del sitio revisados: {len(files)}")
            return

        if action == "upload-all":
            pendientes = compare(ftp, remote_dir, files)
            protegidos = [rel for rel, _ in pendientes if rel in PROTECTED]
            todo = [(rel, why) for rel, why in pendientes if rel not in PROTECTED]
            if protegidos:
                print("Omitidos por proteccion (el servidor es mas nuevo):")
                for rel in protegidos:
                    print(f"  !  {rel}")
            if not todo:
                print("Todo igual: no hay nada que subir.")
                return
        elif action == "upload":
            wanted = sys.argv[2:]
            if not wanted:
                sys.exit("Indica al menos un archivo: python deploy.py upload checador/index.html")
            todo = []
            for rel in wanted:
                rel = Path(rel).as_posix().lstrip("./")
                if rel not in files:
                    sys.exit(f"No se publica o no existe: {rel}")
                todo.append((rel, "indicado manualmente"))
        else:
            sys.exit(f"Accion desconocida: {action}. Usa compare, upload-all o upload <archivos>.")

        print(f"Subiendo {len(todo)} archivo(s) a {remote_dir} ...")
        for rel, _ in todo:
            upload(ftp, remote_dir, rel, files[rel])
            print(f"  subido: {rel}")

        # Verificar que quedo igual
        errores = [rel for rel, _ in todo if sha(remote_bytes(ftp, remote_dir, rel) or b"") != sha(files[rel].read_bytes())]
        if errores:
            print("ADVERTENCIA: no se pudo verificar:")
            for rel in errores:
                print(f"  ?  {rel}")
            sys.exit(1)
        print("Listo. Archivos verificados en el servidor.")
    finally:
        try:
            ftp.quit()
        except Exception:
            ftp.close()


if __name__ == "__main__":
    main()
