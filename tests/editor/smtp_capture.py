"""Loopback-only SMTP capture for the disposable CLI test. Nothing is relayed."""
import asyncio
from datetime import datetime, timedelta, timezone
from pathlib import Path
import secrets
import ssl
import tempfile
import threading

from aiosmtpd.smtp import SMTP, AuthResult, log
from cryptography import x509
from cryptography.hazmat.primitives import hashes, serialization
from cryptography.hazmat.primitives.asymmetric import ec


def certificate(name, issuer=None):
    key = ec.generate_private_key(ec.SECP256R1())
    subject = x509.Name([x509.NameAttribute(x509.NameOID.COMMON_NAME, name)])
    signer, authority = issuer if issuer else (key, subject)
    now = datetime.now(timezone.utc)
    cert = (x509.CertificateBuilder().subject_name(subject).issuer_name(authority)
            .serial_number(x509.random_serial_number()).public_key(key.public_key())
            .not_valid_before(now - timedelta(minutes=5)).not_valid_after(now + timedelta(hours=1))
            .add_extension(x509.BasicConstraints(ca=not issuer, path_length=None), critical=True)
            .add_extension(x509.SubjectAlternativeName([x509.DNSName(name)]), critical=False)
            .sign(signer, hashes.SHA256()))
    return key, cert


def tls_context(folder, case):
    ca_key, ca = certificate('Test CA')
    host = 'other.example.invalid' if case == 'bad_cert' else 'smtp.example.invalid'
    key, leaf = certificate(host, (ca_key, ca.subject))
    if case == 'untrusted':
        _, ca = certificate('Unrelated CA')
    pem = serialization.Encoding.PEM
    (folder / 'ca.pem').write_bytes(ca.public_bytes(pem))
    chain = folder / 'server.pem'
    chain.write_bytes(leaf.public_bytes(pem) + key.private_bytes(
        pem, serialization.PrivateFormat.PKCS8, serialization.NoEncryption()))
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    context.minimum_version = ssl.TLSVersion.TLSv1_2
    context.load_cert_chain(chain)
    chain.unlink()
    return context


class Capture:
    def __init__(self, mode, case):
        if mode not in ('starttls', 'implicit') or (mode == 'implicit' and case == 'missing_tls'):
            raise ValueError('Unsupported TLS mode or case')
        if case not in ('ok', 'missing_tls', 'bad_cert', 'untrusted', 'auth_fail',
                        'rcpt_temp', 'rcpt_perm', 'data_temp', 'data_perm', 'lost_reply', 'timeout'):
            raise ValueError('Unsupported SMTP case')
        self.implicit = mode == 'implicit'
        self.case = case
        self.username, self.password = secrets.token_hex(8), secrets.token_hex(20)
        self.messages = []
        self.auth_count = self.connection_count = 0
        self.encrypted = False

    def authenticate(self, server, session, envelope, mechanism, credentials):
        self.auth_count += 1
        self.encrypted = server.transport.get_extra_info('ssl_object') is not None
        ok = (self.encrypted and self.case != 'auth_fail' and mechanism == 'LOGIN'
              and credentials.login == self.username.encode() and credentials.password == self.password.encode())
        return AuthResult(success=ok, handled=False)

    async def handle_MAIL(self, server, session, envelope, address, options):
        if not session.authenticated or not self.encrypted:
            return '530 Authentication required'
        envelope.mail_from = address
        return '250 OK'

    async def handle_RCPT(self, server, session, envelope, address, options):
        if self.case == 'rcpt_temp':
            return '450 Temporary rejection'
        if self.case == 'rcpt_perm':
            return '550 Permanent rejection'
        envelope.rcpt_tos.append(address)
        return '250 OK'

    async def handle_DATA(self, server, session, envelope):
        self.messages.append((envelope.mail_from, list(envelope.rcpt_tos), envelope.original_content))
        if self.case == 'timeout':
            # Leave the socket open beyond the client's final reply timeout.
            await asyncio.sleep(15)
        if self.case == 'lost_reply':
            server.transport.abort()
            raise asyncio.CancelledError
        if self.case == 'data_temp':
            return '451 Temporary rejection'
        if self.case == 'data_perm':
            return '554 Permanent rejection'
        return '250 Accepted in memory'

    def __enter__(self):
        self.temp = tempfile.TemporaryDirectory()
        folder = Path(self.temp.name).resolve()
        tls = tls_context(folder, self.case)
        self.ca = str(folder / 'ca.pem')
        self.loop = asyncio.new_event_loop()

        def protocol():
            self.connection_count += 1
            upgrade = not self.implicit and self.case != 'missing_tls'
            # For implicit TLS asyncio completes the handshake before SMTP starts.
            return SMTP(self, hostname='smtp.example.invalid', loop=self.loop,
                        tls_context=tls if upgrade else None, require_starttls=upgrade,
                        auth_require_tls=not self.implicit, authenticator=self.authenticate,
                        auth_exclude_mechanism=['PLAIN'], timeout=10)

        self.server = self.loop.run_until_complete(self.loop.create_server(
            protocol, '127.0.0.1', 0, ssl=tls if self.implicit else None))
        self.port = self.server.sockets[0].getsockname()[1]
        self.was_disabled, log.disabled = log.disabled, True
        self.thread = threading.Thread(target=self.loop.run_forever, daemon=True)
        self.thread.start()
        return self

    def __exit__(self, *exc):
        self.loop.call_soon_threadsafe(self.loop.stop)
        self.thread.join()
        try:
            self.server.close()
            pending = asyncio.all_tasks(self.loop)
            for task in pending:
                task.cancel()
            if pending:
                self.loop.run_until_complete(asyncio.gather(*pending, return_exceptions=True))
            self.loop.run_until_complete(self.server.wait_closed())
        finally:
            self.loop.close()
            log.disabled = self.was_disabled
            self.temp.cleanup()
