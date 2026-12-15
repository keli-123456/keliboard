"""Exercise the sealed Web ingress locally, without modifying the supplied runtime."""

import argparse
import os
from pathlib import Path
import subprocess
import tempfile

from operator_report_pair_overlay import patch_pair_controller, patch_pair_inventory, patch_pair_publisher, patch_source_presence


ROOT = Path(__file__).resolve().parents[2]
SERVER = "app/Services/ServerMachine/"
FILES = {
    "app/Http/Controllers/V2/Server/MachineController.php": patch_pair_controller,
    "app/Services/Node/NodeInstanceRegistry.php": None,
    SERVER + "MachineAddressInventory.php": patch_pair_inventory,
    SERVER + "Cloud/MachineFailoverDomainState.php": patch_pair_publisher,
    SERVER + "MachineIdentityGuard.php": patch_source_presence,
    SERVER + "MachineFailoverSourceReports.php": None,
}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("runtime", type=Path, help="Local copy of the already pair-aware, pre-fix Web runtime")
    parser.add_argument("--php", default="php")
    parser.add_argument("--bootstrap", type=Path, default=ROOT / "tests/bootstrap.php")
    args = parser.parse_args()
    with tempfile.TemporaryDirectory() as work:
        work = Path(work)
        requires = []
        for path, patch in FILES.items():
            contents = (args.runtime / path).read_text(encoding="utf-8")
            local = work / Path(path).name
            local.write_bytes((patch(contents) if patch else contents).encode())
            requires.append("require __DIR__ . '/" + local.name + "';")
        # A separate process prevents the synthetic Redis transport reaching any other suite.
        boot = work / "bootstrap.php"
        boot.write_text("<?php\nrequire getenv('KELI_TEST_BOOTSTRAP');\n" + "\n".join(requires), encoding="utf-8")
        return subprocess.run([args.php, "vendor/bin/phpunit", "--bootstrap", str(boot),
                               "--filter", "test_private_overlap_ingress_|test_private_candidate_error_survives",
                               "tests/Integration/PlannedOverlapIngressTest.php"], cwd=ROOT, timeout=90,
                              env={**os.environ, "KELI_TEST_BOOTSTRAP": str(args.bootstrap.resolve())}).returncode


if __name__ == "__main__":
    raise SystemExit(main())
