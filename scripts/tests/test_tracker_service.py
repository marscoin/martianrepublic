"""
The tracker runs as its own unprivileged user (deploy/blockanalyzer.service):
it must start without reading ../.env, and log where the service says.

Run from the repository root:
    python3 -m unittest discover -s scripts/tests -v
"""
import os
import subprocess
import sys
import tempfile
import unittest

SCRIPTS = os.path.abspath(os.path.join(os.path.dirname(__file__), '..'))
UNIT = os.path.join(SCRIPTS, '..', 'deploy', 'blockanalyzer.service')

STARTS = """
import sys, types
def load_dotenv(path):
    raise PermissionError(13, 'Permission denied', path)  # ../.env belongs to the web server
sys.modules['dotenv'] = types.SimpleNamespace(load_dotenv=load_dotenv)
sys.path.insert(0, sys.argv[1])
import track_blockchain
track_blockchain.logger.info('tracker started')
"""


class RunningAsItsOwnUser(unittest.TestCase):
    def test_the_unit_runs_the_tracker_as_an_unprivileged_user(self):
        with open(UNIT) as f:
            unit = f.read()
        self.assertIn('\nUser=blockanalyzer\n', unit)
        self.assertNotIn('User=root', unit)
        self.assertIn('\nNoNewPrivileges=yes\n', unit)
        self.assertIn('\nProtectHome=yes\n', unit)
        self.assertIn('\nEnvironmentFile=/etc/blockanalyzer/tracker.env\n', unit)

    def test_it_starts_without_reading_env_and_logs_where_it_is_told(self):
        try:
            import pymysql, requests  # noqa: F401
        except ImportError:
            self.skipTest('tracker dependencies not installed')
        with tempfile.TemporaryDirectory() as directory:
            log = os.path.join(directory, 'logs', 'track_marscoin.log')
            os.makedirs(os.path.dirname(log))
            env = dict(os.environ, DB_PORT='3306', TRACKER_LOG_FILE=log)
            result = subprocess.run([sys.executable, '-c', STARTS, SCRIPTS], cwd=directory, env=env, capture_output=True, text=True, timeout=60)
            self.assertEqual(result.returncode, 0, result.stderr)
            with open(log) as f:
                self.assertIn('tracker started', f.read())
            self.assertFalse(os.path.exists(os.path.join(directory, 'track_marscoin.log')))


if __name__ == '__main__':
    unittest.main()
