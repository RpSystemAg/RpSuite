"""Use Win32 extended paths for the bundled native Python packages."""

import ntpath
import sys


packages = ntpath.join(sys.base_prefix, "Lib", "site-packages")
prefix = "\\\\?\\"
if packages.startswith(prefix + "UNC\\"):
    packages = "\\\\" + packages[len(prefix + "UNC\\"):]
else:
    packages = packages.removeprefix(prefix)
extended = prefix + ("UNC\\" + packages[2:] if packages.startswith("\\\\") else packages)

# site can add an extended duplicate when Python itself was launched with one.
package_paths = {ntpath.normcase(packages), ntpath.normcase(extended)}
sys.path[:] = [entry for entry in sys.path if ntpath.normcase(entry) not in package_paths]
sys.path.append(extended)
