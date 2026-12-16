import sys
from pyftpdlib.authorizers import DummyAuthorizer
from pyftpdlib.servers import FTPServer
tls = len(sys.argv) > 1
a = DummyAuthorizer(); a.add_user('wehr', 'geheim', '/tmp/feuer-ftp', perm='elradfmwMT')
if tls:
    from pyftpdlib.handlers import TLS_FTPHandler as H
    H.certfile = '/tmp/feuer-ftp.pem'; H.tls_control_required = True; H.tls_data_required = True
else:
    from pyftpdlib.handlers import FTPHandler as H
H.authorizer = a; H.passive_ports = range(30000, 30050)
FTPServer(('127.0.0.1', 2121 if not tls else 2122), H).serve_forever()
