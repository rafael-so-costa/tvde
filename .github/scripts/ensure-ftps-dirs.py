import os
import ssl
import ftplib
from pathlib import Path, PurePosixPath


def required_dirs(files_changed, frontend_changed):
    paths = set()

    if files_changed:
        base = Path('deploy-incremental')

        if not base.is_dir():
            raise RuntimeError('Missing incremental package')

        for file in base.rglob('*'):
            if file.is_file():
                relative = file.relative_to(base).as_posix()
                paths.add(PurePosixPath(relative).parent)

    if frontend_changed:
        base = Path('public/build')

        if not (base / 'manifest.json').is_file():
            raise RuntimeError('Missing frontend manifest')

        for target in ('build', 'core/public/build'):
            paths.add(PurePosixPath(target))

            for directory in base.rglob('*'):
                if directory.is_dir():
                    relative = directory.relative_to(base).as_posix()
                    paths.add(PurePosixPath(target) / relative)

    return sorted(
        {
            parent
            for path in paths
            for parent in (path, *path.parents)
            if parent != PurePosixPath('.')
        },
        key=lambda p: (len(p.parts), p.as_posix())
    )


def ensure_dirs(ftp, paths):
    root = ftp.pwd()

    for path in paths:
        ftp.cwd(root)

        if path.parent != PurePosixPath('.'):
            ftp.cwd(path.parent.as_posix())

        try:
            ftp.cwd(path.name)

        except ftplib.error_perm as exc:
            if not str(exc).startswith('550 '):
                raise

            try:
                ftp.mkd(path.name)

            except ftplib.error_perm as mkdir_exc:
                if not str(mkdir_exc).startswith('550 '):
                    raise

            # Never ignore a failed MKD unless CWD succeeds.
            ftp.cwd(path.name)

        print(
            f'FTPS_DIRECTORY_READY: {path.as_posix()}',
            flush=True
        )

    ftp.cwd(root)


def main():
    host = os.environ.get('FTP_SERVER', '')
    user = os.environ.get('FTP_USERNAME', '')
    password = os.environ.get('FTP_PASSWORD', '')

    if (
        host != 'cpanel170.dnscpanel.com'
        or user != 'frotapro@estaqui.online'
        or not password
        or '\r' in password
        or '\n' in password
    ):
        raise RuntimeError('Invalid FTPS configuration')

    paths = required_dirs(
        os.environ.get('FILES_CHANGED') == 'true',
        os.environ.get('FRONTEND_CHANGED') == 'true'
    )

    ftp = ftplib.FTP_TLS(
        context=ssl.create_default_context(),
        timeout=30
    )

    try:
        ftp.connect(host, 21)
        ftp.auth()
        ftp.login(user, password)
        ftp.prot_p()

        ensure_dirs(ftp, paths)

        print(
            f'FTPS_DIRECTORIES_PASS: {len(paths)}',
            flush=True
        )

    finally:
        ftp.close()


if __name__ == '__main__':
    try:
        main()

    except Exception as exc:
        # Never print connection parameters or credentials.
        code = str(exc)[:3]
        code = code if code.isdigit() else ''

        print(
            f'::error::FTPS_DIRECTORIES_FAIL '
            f'{type(exc).__name__} {code}',
            flush=True
        )

        raise SystemExit(1) from None
