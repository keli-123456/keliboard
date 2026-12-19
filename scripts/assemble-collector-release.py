"""Materialize reviewed sha256sum entries from the effective collector view, never from a live pointer."""
import argparse
import hashlib
import os
from pathlib import Path
import re
import shutil
import tempfile


GUARDS = ("SourceCollector", "Observer", "Offline", "AcceptedReports", "ReportPair", "Pool", "OperatorPermit")
REQUIRED = {"artisan", "composer.json", "composer.lock", "bootstrap/app.php", "routes/console.php",
            "vendor/autoload.php", "vendor/composer/autoload_real.php", "bootstrap/cache/packages.php",
            "scripts/start-failover-collector.sh", "app/Services/RiskCenter/Ipv4Observation.php",
            "app/Console/Commands/CollectMachineFailoverSources.php"}
REQUIRED.update(f"app/Services/ServerMachine/Cloud/MachineFailover{name}.php" for name in GUARDS)


def entries(manifest):
    seen = set()
    if b"\r" in manifest or (manifest and not manifest.endswith(b"\n")):
        raise ValueError("use an LF-terminated sha256sum manifest")
    for line in manifest.decode("utf-8").splitlines():
        match = re.fullmatch(r"([0-9a-f]{64})  ([^\\:\x00-\x1f]+)", line)
        if not match:
            raise ValueError("invalid sha256sum entry")
        digest, name = match.groups()
        parts = name.split("/")
        if (any(not p or p in {".", ".."} or p.startswith(".env") for p in parts)
                or name not in REQUIRED and parts[0] not in
                {"app", "bootstrap", "config", "vendor", "routes", "resources", "library", "plugins-core",
                 "database", "lang"}
                or name.startswith("bootstrap/cache/") and name != "bootstrap/cache/packages.php"
                or parts[0] == "database" and not name.startswith(("database/seeders/", "database/factories/"))
                or name == "config/v2board.php"):
            raise ValueError("non-code entry in release manifest")
        if name in seen:
            raise ValueError("duplicate release entry")
        seen.add(name)
        yield name, digest
    if not REQUIRED.issubset(seen):
        raise ValueError("incomplete collector runtime manifest")


def assemble(source, manifest, releases):
    source, releases = source.resolve(strict=True), releases.resolve(strict=True)
    if source == releases or source in releases.parents or releases in source.parents:
        raise ValueError("release store must be independent of source")
    release = releases / hashlib.sha256(manifest).hexdigest()
    if os.path.lexists(release):
        raise FileExistsError("collector release already exists")
    files = dict(entries(manifest))
    # Optional runtime classes (notably DomainState) change behavior merely by
    # existing. A selected-files manifest must not silently drop such overlays.
    for folder in ("app", "routes", "library", "plugins-core", "vendor"):
        for path in (source / folder).rglob("*.php"):
            if path.relative_to(source).as_posix() not in files:
                raise ValueError("effective PHP file missing from collector manifest")
    stage = Path(tempfile.mkdtemp(prefix=".assembling-", dir=releases))
    try:
        for name, digest in files.items():
            src, dst = source / name, stage / name
            if src.resolve(strict=True) != src or not src.is_file():
                raise ValueError("materialized regular files required")
            dst.parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(src, dst)  # Independent inode, even if source is a hard link.
            with dst.open("rb") as copied:
                if hashlib.file_digest(copied, "sha256").hexdigest() != digest:
                    raise ValueError(f"release hash mismatch: {name}")
            dst.chmod(0o644)
        (stage / "storage").mkdir()
        for empty in ("config", "plugins"):
            if (source / empty).is_dir():
                if empty == "plugins" and any((source / empty).iterdir()):
                    raise ValueError("unexpected external plugins in collector view")
                (stage / empty).mkdir(exist_ok=True)
        (stage / "bootstrap/cache").mkdir(exist_ok=True)
        (stage / "collector.sha256").write_bytes(manifest)
        (stage / "collector.sha256").chmod(0o644)
        for directory, _, _ in os.walk(stage):
            Path(directory).chmod(0o755)
        stage.rename(release)
        return release
    finally:
        if stage.exists():
            shutil.rmtree(stage)


if __name__ == "__main__":
    cli = argparse.ArgumentParser(description=__doc__)
    for arg in ("effective_code_tree", "reviewed_manifest", "collector_releases"):
        cli.add_argument(arg, type=Path)
    args = cli.parse_args()
    print(assemble(args.effective_code_tree, args.reviewed_manifest.read_bytes(), args.collector_releases))
