#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
watchandwager_fetch.py
Descarga JSON de WatchAndWager con huella TLS/HTTP2 de Chrome (curl_cffi).

Cloudflare responde 403 "Just a moment..." a la huella de cURL/OpenSSL que usa PHP.
Este helper usa la misma pila de curl-impersonate que un Chrome real, por lo que
atraviesa el challenge usando el proxy configurado.

Salida:
  - JSON crudo por stdout (o escrito con --out de forma atómica).
  - Diagnóstico por stderr (nunca credenciales).

Códigos de salida:
   0  OK
  10  HTTP distinto de 200 (incluye challenge de Cloudflare)
  11  JSON inválido o sin la clave esperada
  12  Excepción de red/TLS
  20  curl_cffi no instalado
  21  Argumentos inválidos
"""
from __future__ import annotations

import argparse
import json
import os
import sys
import time


def parse_args() -> argparse.Namespace:
    parser = argparse.ArgumentParser(description="Fetch WatchAndWager JSON con impersonación de Chrome")
    parser.add_argument("--url", required=True, help="URL a descargar")
    parser.add_argument("--out", default="", help="Archivo de salida (si se omite, escribe en stdout)")
    parser.add_argument("--proxy", default=os.environ.get("WW_PROXY", ""), help="Proxy HTTP, ej: http://host:port")
    parser.add_argument("--proxy-user", default=os.environ.get("WW_PROXY_USER", ""), help="Usuario del proxy")
    parser.add_argument("--proxy-pass", default=os.environ.get("WW_PROXY_PASS", ""), help="Clave del proxy")
    parser.add_argument("--impersonate", default=os.environ.get("WW_IMPERSONATE", "chrome"), help="Perfil de navegador")
    parser.add_argument("--timeout", type=int, default=int(os.environ.get("WW_TIMEOUT", "45")), help="Timeout en segundos")
    parser.add_argument("--retries", type=int, default=int(os.environ.get("WW_RETRIES", "2")), help="Reintentos")
    parser.add_argument("--expected-key", default="", help="Clave JSON obligatoria, ej: card_list")
    parser.add_argument("--meta", default="", help="Archivo JSON con metadatos de la respuesta (bytes, encoding, etag)")
    return parser.parse_args()


def write_atomic(path: str, payload: bytes) -> None:
    directory = os.path.dirname(os.path.abspath(path))
    os.makedirs(directory, exist_ok=True)
    tmp = f"{path}.tmp.{os.getpid()}"
    with open(tmp, "wb") as fh:
        fh.write(payload)
        fh.flush()
        os.fsync(fh.fileno())
    os.replace(tmp, path)


def main() -> int:
    args = parse_args()

    if not args.url.lower().startswith("https://"):
        print("[fetch] Solo se permiten URLs https://", file=sys.stderr)
        return 21

    try:
        from curl_cffi import requests as cffi_requests
    except Exception as exc:  # pragma: no cover
        print(f"[fetch] curl_cffi no está disponible: {exc.__class__.__name__}: {exc}", file=sys.stderr)
        print("[fetch] Instala con: python -m pip install curl_cffi", file=sys.stderr)
        return 20

    proxy_url = (args.proxy or "").strip() or None
    proxy_auth = None
    if args.proxy_user:
        proxy_auth = (args.proxy_user, args.proxy_pass)

    attempts = max(1, int(args.retries))
    last_error = "sin intentos"

    for attempt in range(1, attempts + 1):
        started = time.monotonic()
        try:
            response = cffi_requests.get(
                args.url,
                impersonate=args.impersonate,
                proxy=proxy_url,
                proxy_auth=proxy_auth,
                timeout=args.timeout,
                allow_redirects=True,
                headers={
                    "Accept": "application/json, text/plain, */*",
                    "Accept-Language": "en-US,en;q=0.9",
                    "Cache-Control": "no-cache",
                },
            )
        except Exception as exc:
            last_error = f"{exc.__class__.__name__}: {exc}"
            print(f"[fetch] intento {attempt}/{attempts}: {last_error}", file=sys.stderr)
            time.sleep(min(1.0 * attempt, 3.0))
            continue

        elapsed = time.monotonic() - started
        body = response.content

        if response.status_code != 200:
            is_challenge = b"Just a moment" in body[:8192]
            last_error = f"HTTP {response.status_code}" + (" (challenge Cloudflare)" if is_challenge else "")
            print(
                f"[fetch] intento {attempt}/{attempts}: {last_error} bytes={len(body)} {elapsed:.2f}s",
                file=sys.stderr,
            )
            time.sleep(min(1.0 * attempt, 3.0))
            continue

        try:
            data = json.loads(body)
        except Exception as exc:
            last_error = f"JSON inválido: {exc.__class__.__name__}"
            print(f"[fetch] intento {attempt}/{attempts}: {last_error}", file=sys.stderr)
            time.sleep(min(1.0 * attempt, 3.0))
            continue

        if args.expected_key and not (isinstance(data, dict) and args.expected_key in data):
            last_error = f"JSON sin la clave '{args.expected_key}'"
            print(f"[fetch] intento {attempt}/{attempts}: {last_error}", file=sys.stderr)
            time.sleep(min(1.0 * attempt, 3.0))
            continue

        if args.out:
            write_atomic(args.out, body)
        else:
            sys.stdout.buffer.write(body)
            sys.stdout.buffer.flush()

        if args.meta:
            meta = {
                "http": response.status_code,
                "raw_bytes": len(body),
                "wire_bytes": int(response.headers.get("content-length") or 0),
                "encoding": (response.headers.get("content-encoding") or "identity").lower(),
                "etag": response.headers.get("etag") or "",
            }
            write_atomic(args.meta, json.dumps(meta).encode("utf-8"))

        print(
            f"[fetch] OK HTTP 200 bytes={len(body)} enc={response.headers.get('content-encoding') or 'identity'} {elapsed:.2f}s intento={attempt} impersonate={args.impersonate}",
            file=sys.stderr,
        )
        return 0

    print(f"[fetch] FALLO: {last_error}", file=sys.stderr)
    return 10


if __name__ == "__main__":
    raise SystemExit(main())
