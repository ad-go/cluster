# Un server FTP minimal pentru setup.sh: un singur cont, închis într-un folder.
# Utilizare: python3 ftpd.py <port> <folder> <utilizator> <parolă>
import os, socket, socketserver, sys

PORT, ROOT, USER, PASSWORD = int(sys.argv[1]), os.path.realpath(sys.argv[2]), sys.argv[3], sys.argv[4]


class Session(socketserver.StreamRequestHandler):
    def reply(self, text):
        self.wfile.write((text + '\r\n').encode())

    def path(self, name):
        full = os.path.realpath(os.path.join(ROOT, (name if name.startswith('/') else self.cwd + '/' + name).lstrip('/')))
        return full if full == ROOT or full.startswith(ROOT + os.sep) else None

    def data(self):
        conn, _ = self.passive.accept()
        self.passive.close()
        return conn

    def handle(self):
        self.cwd, self.passive, user, logged = '/', None, '', False
        self.reply('220 ready')
        for raw in self.rfile:
            command, _, arg = raw.decode('utf-8', 'replace').strip().partition(' ')
            command = command.upper()
            if command == 'USER':
                user = arg
                self.reply('331 password')
            elif command == 'PASS':
                logged = user == USER and arg == PASSWORD
                self.reply('230 ok' if logged else '530 wrong login')
            elif command == 'QUIT':
                self.reply('221 bye')
                return
            elif not logged:
                self.reply('530 log in first')
            elif command == 'PWD':
                self.reply('257 "%s"' % self.cwd)
            elif command in ('TYPE', 'NOOP'):
                self.reply('200 ok')
            elif command == 'CWD':
                full = self.path(arg)
                if full and os.path.isdir(full):
                    self.cwd = '/' + os.path.relpath(full, ROOT).replace(os.sep, '/').strip('.')
                    self.reply('250 ok')
                else:
                    self.reply('550 no such folder')
            elif command == 'MKD':
                full = self.path(arg)
                try:
                    os.mkdir(full)
                    self.reply('257 created')
                except Exception:
                    self.reply('550 cannot create')
            elif command in ('EPSV', 'PASV'):
                self.passive = socket.socket()
                self.passive.bind(('127.0.0.1', 0))
                self.passive.listen(1)
                port = self.passive.getsockname()[1]
                self.reply('229 ok (|||%d|)' % port if command == 'EPSV' else '227 ok (127,0,0,1,%d,%d)' % (port >> 8, port & 255))
            elif command == 'STOR':
                full = self.path(arg)
                if not full:
                    self.reply('553 not allowed')
                    continue
                self.reply('150 send')
                conn = self.data()
                with open(full, 'wb') as out:
                    while chunk := conn.recv(65536):
                        out.write(chunk)
                conn.close()
                self.reply('226 stored')
            elif command == 'DELE':
                full = self.path(arg)
                try:
                    os.remove(full)
                    self.reply('250 deleted')
                except Exception:
                    self.reply('550 cannot delete')
            else:
                self.reply('502 not implemented')


class Server(socketserver.ThreadingTCPServer):
    allow_reuse_address = True
    daemon_threads = True


Server(('127.0.0.1', PORT), Session).serve_forever()
