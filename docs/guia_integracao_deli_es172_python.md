# Guia de Integração Python — Relógio de Ponto Deli ES172

> **Escopo:** exclusivamente o modelo **Deli ES172** (rede LAN/Wi-Fi).
> **Base normativa:** *DELI Offline SDK Protocol* (v. 1-25-2025) e *AttendLogServer Sample Program Usage Guide*. Tudo o que aqui está marcado como "regra oficial" vem destes dois documentos. O que **não** vem deles está assinalado em [§12 – Pontos a validar no aparelho](#12-pontos-que-a-documentação-não-define-validar-no-aparelho).
> **Linguagem:** Python 3.11+.

---

## 0. Correção importante ao guia anterior (`integracao_relogio_deli.md`)

O guia anterior descrevia o ES172 como um **cliente TCP puro** que envia bytes para um socket na porta `7005`, com um byte de ACK `0x06`. **Isso não consta da documentação oficial.** O protocolo oficial é:

| Guia anterior (não suportado pela doc oficial) | Protocolo oficial |
|---|---|
| Socket TCP cru, bytes/hexadecimal | **HTTP/HTTPS com corpo JSON** |
| Porta `7005` | Sem porta fixa na doc; o URL de upload é configurado por comando (`target_uri`) |
| ACK `b'\x06'` | Resposta JSON `{"next_upload_pos": N}` |
| Servidor Python decodifica bytes | Servidor Python recebe `POST` JSON (ex.: FastAPI) |

**Não use o script de sockets do guia anterior.** Este guia substitui-o.

---

## 1. Como o ES172 comunica (regras oficiais)

O aparelho fala HTTP(S) em **dois sentidos**:

```
 ┌────────────────────────┐   (A) PUSH — o relógio envia marcações     ┌──────────────────────┐
 │                        │ ─────────────────────────────────────────► │  Servidor Python     │
 │      Deli ES172        │      POST http(s)://<seu-servidor>/...     │  (FastAPI receiver)  │
 │  (servidor HTTP/HTTPS  │                                            │                      │
 │   + cliente HTTP)      │ ◄───────────────────────────────────────── │  + Cliente de        │
 │                        │   (B) PULL/CONTROLO — a app comanda o      │    controlo (httpx)  │
 └────────────────────────┘       POST http(s)://<ip>/control?api_key= └──────────────────────┘
```

### 1.1 (B) Interface de controlo — a app fala com o relógio

- **URL:** `http(s)://<IP ou DNS do relógio>/control?api_key=<API key>`
- **Método:** sempre `POST`.
- **Autenticação:** o aparelho só aceita comandos se a `api_key` coincidir com a configurada (definida via `SetSecurityConfig`).
- **Defeito de fábrica:** HTTP **ligado**, HTTPS **desligado**.

**Pedido:**
```json
{ "mid": "a123456", "cmd": "GetUserInfo", "payload": { } }
```
- `mid`: ID da mensagem, **máx. 32 caracteres**; a resposta devolve o mesmo `mid`.
- `cmd`: operação a executar.
- `payload`: depende do `cmd`.

**Resposta de sucesso sem dados:** `{ "mid": "...", "result": "Success", "payload": {} }`
**Resposta com dados:** `{ "mid": "...", "result": "<TipoDeResultado>", "payload": { ... } }`
**Erro:** `{ "mid": "...", "result": "Error", "payload": { "code": "user_id_not_exists", "arguments": [12] } }`

### 1.2 (A) Envio automático de marcações — o relógio fala com a app

Configurado com `ConfigAttendLogUploader` (`target_uri` + `interval` de **5 a 3600 segundos**). Fluxo oficial:

1. **Handshake** — o relógio envia `POST {}` (objecto vazio) ao `target_uri`.
   O servidor responde com a **posição** a partir da qual o relógio deve enviar: `{"next_upload_pos": 50}`, ou `{}` se ainda não recebeu nada deste relógio.
2. **Lotes periódicos** — o relógio envia:
   ```json
   { "start_pos": 50, "next_pos": 100,
     "logs": [ { "user_id": "1", "time": "2020-04-01T08:10:05", "mode": "face" } ] }
   ```
   O servidor responde `{"next_upload_pos": 100}` (normalmente igual ao `next_pos` recebido).

Esta troca `next_pos` → `next_upload_pos` **é o mecanismo de confirmação** (substitui o "ACK" do guia anterior). Se o servidor não avançar a posição, o relógio não avança.

### 1.3 Formato de uma marcação (`logs[]`)

| Campo | Significado oficial |
|---|---|
| `user_id` | ID do utilizador autenticado (string) |
| `time` | Hora da verificação, **ISO 8601** (`2020-04-01T08:10:05`, sem fuso na doc) |
| `mode` | Método de autenticação; **lista separada por vírgulas** de: `face`, `fp`, `card`, `pwd` |

---

## 2. Arquitectura recomendada

**PUSH como via principal + PULL como reconciliação.**

| Via | Comando(s) | Função |
|---|---|---|
| **PUSH** (principal) | `ConfigAttendLogUploader` + endpoint no seu servidor | Marcações quase em tempo real, sem polling |
| **PULL** (reconciliação) | `GetAttendLog` (+ `GetAttendLogUploaderStatus`) | Recuperar lacunas (servidor em baixo, rede caiu), auditoria, 1.ª carga |
| **Gestão** | `SetUserInfo`, `DeleteUserInfo`, `LockDevice`, `SetDeviceTime`… | Sincronizar utilizadores e hora a partir da sua aplicação |

Princípios:

1. **Persistir primeiro, confirmar depois.** Só devolva `next_upload_pos` depois do `COMMIT`.
2. **Idempotência.** Push e pull podem entregar a mesma marcação; a BD deduplica.
3. **Cursor por dispositivo**, guardado na BD.
4. **Hora do aparelho ≠ UTC.** Guarde a hora local original e a convertida.
5. **Um pedido de cada vez por relógio** no canal de controlo.

---

## 3. Pré-requisitos de rede

1. **Servidor com IP fixo** (ou DNS interno) alcançável pelo relógio. Ex.: `192.168.1.50`.
2. **Relógio com IP fixo/reserva DHCP.** Pode definir por comando (`SetNetworkConfig`) ou pelo menu do aparelho.
3. **Firewall do servidor** a permitir a porta HTTP(S) do receiver (ex.: `8000`).
4. **Firewall/VLAN** a permitir que o servidor alcance o relógio na porta HTTP(S) do aparelho.
5. **Relógio e servidor na mesma rede** (ou com rota entre elas). Não exponha `/control` à Internet.

> A doc oficial só indica `http(s)://<IP>/control`, por isso o código assume as portas normais (80/443) e permite override.

---

## 4. Instalação e estrutura do projecto

```bash
python -m venv .venv && source .venv/bin/activate
pip install fastapi "uvicorn[standard]" httpx "sqlalchemy>=2" pytest
```

```
deli_es172/
├── app/
│   ├── __init__.py
│   ├── config.py        # variáveis de ambiente
│   ├── db.py            # modelos SQLAlchemy
│   ├── deli_client.py   # cliente do canal de controlo (/control)
│   ├── ingest.py        # normalização + gravação idempotente
│   ├── receiver.py      # endpoint de upload (PUSH)
│   ├── sync.py          # PULL incremental e sincronização de utilizadores
│   ├── provision.py     # configuração inicial de um relógio
│   └── cli.py           # comandos de linha
└── tests/
    └── test_deli.py
```

---

## 5. Código

### 5.1 `app/config.py`

```python
# FILE: app/config.py
import os

DATABASE_URL = os.getenv("DATABASE_URL", "sqlite:///./deli.db")

# URL base pelo qual o RELÓGIO alcança este servidor (não use localhost).
PUBLIC_BASE_URL = os.getenv("PUBLIC_BASE_URL", "http://192.168.1.50:8000")

# Fuso horário em que o relógio mantém a sua hora (a doc não define fuso).
DEFAULT_TZ = os.getenv("DEVICE_TZ", "Africa/Luanda")

# Intervalo de envio (s). Oficial: inteiro entre 5 e 3600.
UPLOAD_INTERVAL = int(os.getenv("UPLOAD_INTERVAL", "60"))
```

### 5.2 `app/db.py`

```python
# FILE: app/db.py
from __future__ import annotations
import secrets
from datetime import datetime, timezone
from typing import Optional

from sqlalchemy import (DateTime, ForeignKey, Integer, String, UniqueConstraint,
                        create_engine)
from sqlalchemy.orm import (DeclarativeBase, Mapped, mapped_column, sessionmaker)

from .config import DATABASE_URL, DEFAULT_TZ

engine = create_engine(DATABASE_URL)
SessionLocal = sessionmaker(engine, expire_on_commit=False)


def utcnow() -> datetime:
    return datetime.now(timezone.utc)


class Base(DeclarativeBase):
    pass


class Device(Base):
    __tablename__ = "devices"

    id: Mapped[int] = mapped_column(primary_key=True)
    name: Mapped[str] = mapped_column(String(80))
    device_uid: Mapped[Optional[str]] = mapped_column(String(32), unique=True)  # GetDeviceUid
    ip: Mapped[str] = mapped_column(String(255))          # IP ou DNS do relógio
    port: Mapped[Optional[int]] = mapped_column(Integer)  # None = 80/443
    use_https: Mapped[bool] = mapped_column(default=False)
    api_key: Mapped[str] = mapped_column(String(128))     # chave do canal /control
    upload_token: Mapped[str] = mapped_column(
        String(64), unique=True, default=lambda: secrets.token_urlsafe(24))
    timezone: Mapped[str] = mapped_column(String(64), default=DEFAULT_TZ)

    push_cursor: Mapped[Optional[int]] = mapped_column(Integer)  # próximo next_upload_pos
    pull_cursor: Mapped[Optional[int]] = mapped_column(Integer)  # próximo start_pos do GetAttendLog
    last_seen_at: Mapped[Optional[datetime]] = mapped_column(DateTime(timezone=True))


class AttendLog(Base):
    __tablename__ = "attend_logs"
    __table_args__ = (UniqueConstraint("device_id", "user_id", "punched_at",
                                       name="uq_device_user_time"),)

    id: Mapped[int] = mapped_column(primary_key=True)
    device_id: Mapped[int] = mapped_column(ForeignKey("devices.id"), index=True)
    user_id: Mapped[str] = mapped_column(String(64), index=True)
    punched_at: Mapped[datetime] = mapped_column(DateTime)  # hora LOCAL do relógio (como recebida)
    punched_at_utc: Mapped[datetime] = mapped_column(DateTime(timezone=True), index=True)
    modes: Mapped[str] = mapped_column(String(64), default="")  # ex.: "face" ou "card,fp"
    device_pos: Mapped[Optional[int]] = mapped_column(Integer)  # posição aproximada no relógio
    source: Mapped[str] = mapped_column(String(8))              # "push" | "pull"
    received_at: Mapped[datetime] = mapped_column(DateTime(timezone=True), default=utcnow)


def init_db() -> None:
    Base.metadata.create_all(engine)
```

### 5.3 `app/deli_client.py` — canal de controlo

```python
# FILE: app/deli_client.py
from __future__ import annotations
import uuid
from contextlib import contextmanager
from typing import Any, Iterator, Optional

import httpx


class DeliError(Exception):
    """Erro devolvido pelo relógio (result == 'Error') ou violação do protocolo."""

    def __init__(self, code: str, arguments: Optional[list] = None):
        super().__init__(f"{code} {arguments or ''}".strip())
        self.code = code
        self.arguments = arguments or []


class DeliClient:
    def __init__(self, ip: str, api_key: str, *, port: Optional[int] = None,
                 https: bool = False, verify_tls: bool = True,
                 timeout: float = 10.0, transport: Optional[httpx.BaseTransport] = None):
        host = f"{ip}:{port}" if port else ip
        self.url = f"{'https' if https else 'http'}://{host}/control"
        self.api_key = api_key
        self._http = httpx.Client(timeout=timeout, verify=verify_tls, transport=transport)

    def close(self) -> None:
        self._http.close()

    def __enter__(self): return self
    def __exit__(self, *exc): self.close()

    # ---- núcleo ---------------------------------------------------------
    def call(self, cmd: str, payload: Optional[dict] = None,
             expect: Optional[str] = None) -> dict[str, Any]:
        mid = uuid.uuid4().hex                      # 32 chars: respeita o limite oficial
        body = {"mid": mid, "cmd": cmd, "payload": payload or {}}
        r = self._http.post(self.url, params={"api_key": self.api_key}, json=body)
        r.raise_for_status()
        data = r.json()
        if data.get("mid") != mid:
            raise DeliError("mid_mismatch", [data.get("mid")])
        result = data.get("result")
        if result == "Error":
            p = data.get("payload") or {}
            raise DeliError(p.get("code", "unknown"), p.get("arguments"))
        if expect and result != expect:
            raise DeliError("unexpected_result", [result])
        return data.get("payload") or {}

    # ---- informação do dispositivo -------------------------------------
    def version_info(self):      return self.call("GetVersionInfo", expect="VersionInfo")
    def capabilities(self):      return self.call("GetDeviceCapabilities", expect="DeviceCapabilities")
    def device_uid(self) -> str: return self.call("GetDeviceUid", expect="DeviceUid")["device_uid"]
    def capacity(self):          return self.call("GetCapacityLimit", expect="CapacityLimit")
    def usage(self):             return self.call("GetCurrentUsage", expect="CurrentUsage")
    def network_config(self):    return self.call("GetNetworkConfig", expect="NetworkConfig")

    # ---- hora -----------------------------------------------------------
    def get_time(self) -> str:   return self.call("GetDeviceTime", expect="DeviceTime")["time"]
    def set_time(self, iso: str): return self.call("SetDeviceTime", {"time": iso}, expect="Success")

    # ---- marcações ------------------------------------------------------
    def get_attend_log(self, start_pos: Optional[int] = None):
        payload = {} if start_pos is None else {"start_pos": start_pos}
        return self.call("GetAttendLog", payload, expect="AttendLog")

    def erase_attend_log(self, end_pos: int):
        return self.call("EraseAttendLog", {"end_pos": end_pos}, expect="Success")

    def config_uploader(self, target_uri: str, interval: int):
        if not 5 <= interval <= 3600:
            raise ValueError("interval deve estar entre 5 e 3600 segundos")
        return self.call("ConfigAttendLogUploader",
                         {"target_uri": target_uri, "interval": interval}, expect="Success")

    def uploader_status(self):
        return self.call("GetAttendLogUploaderStatus", expect="AttendLogUploaderStatus")

    # ---- segurança ------------------------------------------------------
    def set_security(self, **payload):
        """api_key, enable_http ('yes'/'no'), tls_conf{...}. Ver §9 antes de usar."""
        return self.call("SetSecurityConfig", payload, expect="Success")

    # ---- utilizadores ---------------------------------------------------
    def iter_user_ids(self) -> Iterator[str]:
        pos: Optional[int] = None
        while True:
            p = self.call("GetUserIdList", {} if pos is None else {"start_pos": pos},
                          expect="UserIdList")
            yield from p.get("user_id", [])
            pos = p.get("next_page_pos")
            if pos is None:                          # sem next_page_pos = fim da lista
                return

    def get_user(self, user_id: str, *, with_templates: bool = False) -> dict:
        info = self.call("GetUserInfo", {"id": str(user_id)}, expect="UserInfo")
        if not with_templates:                       # biometria é dado sensível
            for k in ("fp", "face", "palm", "password"):
                info.pop(k, None)
        return info

    def set_user(self, user_id: str, **fields):
        """Campos omitidos mantêm o valor actual (regra oficial). Se o ID não existir, é criado."""
        return self.call("SetUserInfo", {"id": str(user_id), **fields}, expect="Success")

    def delete_user(self, user_id: str):
        return self.call("DeleteUserInfo", {"id": str(user_id)}, expect="Success")

    def lock(self, locked: bool):
        return self.call("LockDevice", {"is_locked": "yes" if locked else "no"}, expect="Success")

    @contextmanager
    def locked(self):
        """Recomendação oficial: bloquear o aparelho ao alterar utilizadores."""
        self.lock(True)
        try:
            yield self
        finally:
            self.lock(False)
```

### 5.4 `app/ingest.py` — normalização e gravação idempotente

```python
# FILE: app/ingest.py
from __future__ import annotations
import logging
from datetime import datetime, timezone
from typing import Iterable
from zoneinfo import ZoneInfo

from sqlalchemy.exc import IntegrityError
from sqlalchemy.orm import Session

from .db import AttendLog, Device

log = logging.getLogger("deli.ingest")
KNOWN_MODES = {"face", "fp", "card", "pwd"}   # lista oficial de `mode`


def parse_modes(raw: str | None) -> list[str]:
    """'face', 'card,fp', 'face ' (a doc tem um espaço a mais num exemplo) -> lista limpa."""
    return sorted({m.strip().lower() for m in (raw or "").split(",") if m.strip()})


def parse_time(raw: str, tz_name: str) -> tuple[datetime, datetime]:
    """Devolve (hora_local_naive, hora_utc). A doc dá ISO 8601 sem fuso -> assume o fuso do relógio."""
    dt = datetime.fromisoformat(raw.strip())
    if dt.tzinfo is not None:                       # defesa: se vier com offset, respeita-o
        return dt.replace(tzinfo=None), dt.astimezone(timezone.utc)
    return dt, dt.replace(tzinfo=ZoneInfo(tz_name)).astimezone(timezone.utc)


def save_logs(session: Session, device: Device, logs: Iterable[dict],
              start_pos: int, source: str) -> int:
    """Grava marcações de forma idempotente. Devolve quantas eram novas.
    Registos malformados são ignorados (e registados em log) para o relógio não ficar preso a reenviá-los."""
    inserted = 0
    for i, item in enumerate(logs):
        try:
            local, utc = parse_time(item["time"], device.timezone)
            row = AttendLog(device_id=device.id, user_id=str(item["user_id"]),
                            punched_at=local, punched_at_utc=utc,
                            modes=",".join(parse_modes(item.get("mode"))),
                            device_pos=start_pos + i, source=source)
        except (KeyError, ValueError, TypeError) as exc:
            log.warning("marcação inválida ignorada (%s): %r", exc, item)
            continue
        try:
            with session.begin_nested():            # savepoint: duplicado não aborta o lote
                session.add(row)
                session.flush()
            inserted += 1
        except IntegrityError:
            pass                                    # já existia (push/pull repetido)
    return inserted
```

### 5.5 `app/receiver.py` — endpoint PUSH

```python
# FILE: app/receiver.py
import json
import logging
from contextlib import asynccontextmanager

from fastapi import FastAPI, HTTPException, Request
from sqlalchemy import select

from .db import Device, SessionLocal, init_db, utcnow
from .ingest import save_logs

log = logging.getLogger("deli.receiver")


@asynccontextmanager
async def lifespan(_: FastAPI):
    init_db()
    yield


app = FastAPI(title="Receptor Deli ES172", lifespan=lifespan)


@app.post("/deli/upload/{token}")
async def upload(token: str, request: Request):
    raw = await request.body()
    try:
        body = json.loads(raw) if raw.strip() else {}
    except json.JSONDecodeError:
        raise HTTPException(400, "JSON inválido")

    with SessionLocal() as s:
        dev = s.scalar(select(Device).where(Device.upload_token == token))
        if dev is None:
            raise HTTPException(404)                # token desconhecido: não revelar nada
        dev.last_seen_at = utcnow()

        # 1) Handshake oficial: o relógio envia {} e pergunta de onde deve começar.
        if not body:
            s.commit()
            return {"next_upload_pos": dev.push_cursor} if dev.push_cursor is not None else {}

        # 2) Lote de marcações.
        if "logs" not in body or "next_pos" not in body:
            raise HTTPException(422, "esperado start_pos/next_pos/logs")
        start_pos = int(body.get("start_pos", 0))
        next_pos = int(body["next_pos"])

        if dev.push_cursor is not None and start_pos != dev.push_cursor:
            log.warning("device=%s start_pos=%s != cursor=%s (tratado por dedupe)",
                        dev.id, start_pos, dev.push_cursor)

        new = save_logs(s, dev, body["logs"], start_pos, "push")
        dev.push_cursor = next_pos                  # avança o cursor na MESMA transacção
        s.commit()                                  # só confirma ao relógio depois do commit
        log.info("device=%s lote %s..%s (%s novas)", dev.id, start_pos, next_pos, new)
        return {"next_upload_pos": next_pos}
```

Arranque:
```bash
export PUBLIC_BASE_URL=http://192.168.1.50:8000
uvicorn app.receiver:app --host 0.0.0.0 --port 8000
```

### 5.6 `app/sync.py` — PULL incremental e utilizadores

```python
# FILE: app/sync.py
from __future__ import annotations
from sqlalchemy.orm import Session

from .db import Device
from .deli_client import DeliClient
from .ingest import save_logs


def pull_logs(session: Session, dev: Device, client: DeliClient, max_pages: int = 10_000) -> int:
    """Download incremental: continua a partir do último next_pos guardado (regra oficial)."""
    pos = dev.pull_cursor or 0
    total = 0
    for _ in range(max_pages):
        page = client.get_attend_log(pos)
        logs = page.get("logs", [])
        if logs:
            total += save_logs(session, dev, logs, page.get("start_pos", pos), "pull")
        nxt = page.get("next_pos", pos)
        if not logs or nxt <= pos:                  # fim: sem registos ou sem progresso
            break
        pos = nxt
        dev.pull_cursor = pos
        session.commit()                            # dados + cursor na mesma transacção
    session.commit()
    return total


def push_user(client: DeliClient, user_id: str, name: str, *, depart: str | None = None,
              privilege: str = "user", card: str | None = None, password: str | None = None) -> None:
    """Cria/actualiza um utilizador no ES172 com o aparelho bloqueado (recomendação oficial)."""
    fields = {"name": name, "privilege": privilege}   # privilege: user | manager | admin
    if depart: fields["depart"] = depart
    if card: fields["card"] = card
    if password: fields["password"] = password
    with client.locked():
        client.set_user(user_id, **fields)


def remove_user(client: DeliClient, user_id: str) -> None:
    with client.locked():
        client.delete_user(user_id)
```

### 5.7 `app/provision.py` — configuração inicial de um ES172

```python
# FILE: app/provision.py
from __future__ import annotations
from datetime import datetime
from zoneinfo import ZoneInfo

from sqlalchemy.orm import Session

from .config import PUBLIC_BASE_URL, UPLOAD_INTERVAL
from .db import Device
from .deli_client import DeliClient


def provision(session: Session, dev: Device, client: DeliClient) -> dict:
    """1) valida o aparelho  2) regista UID  3) acerta a hora  4) activa o envio automático."""
    caps = client.capabilities()
    if not (caps.get("ethernet") or caps.get("wifi")):
        raise RuntimeError("Este aparelho não reporta rede (ethernet/wifi): não serve para PUSH.")

    dev.device_uid = client.device_uid()
    info = {"version": client.version_info(), "capabilities": caps,
            "capacity": client.capacity(), "usage": client.usage()}

    now_local = datetime.now(ZoneInfo(dev.timezone)).replace(tzinfo=None, microsecond=0)
    client.set_time(now_local.isoformat())          # ISO 8601, ex.: 2026-10-21T10:30:00

    target = f"{PUBLIC_BASE_URL.rstrip('/')}/deli/upload/{dev.upload_token}"
    client.config_uploader(target, UPLOAD_INTERVAL)
    info["upload_target"] = target
    info["uploader_status"] = client.uploader_status()
    session.commit()
    return info
```

### 5.8 `app/cli.py`

```python
# FILE: app/cli.py
import argparse
import json
import secrets

from .db import Device, SessionLocal, init_db
from .deli_client import DeliClient
from .provision import provision
from .sync import pull_logs


def _client(d: Device) -> DeliClient:
    return DeliClient(d.ip, d.api_key, port=d.port, https=d.use_https)


def main() -> None:
    ap = argparse.ArgumentParser(prog="deli")
    sub = ap.add_subparsers(dest="cmd", required=True)

    a = sub.add_parser("add-device")
    a.add_argument("--name", required=True)
    a.add_argument("--ip", required=True)
    a.add_argument("--api-key", required=True, help="API key actual do relógio")
    a.add_argument("--port", type=int)
    a.add_argument("--https", action="store_true")

    for n in ("provision", "pull", "status"):
        p = sub.add_parser(n)
        p.add_argument("--device-id", type=int, required=True)

    args = ap.parse_args()
    init_db()
    with SessionLocal() as s:
        if args.cmd == "add-device":
            d = Device(name=args.name, ip=args.ip, api_key=args.api_key,
                       port=args.port, use_https=args.https)
            s.add(d); s.commit()
            print(f"device_id={d.id}  upload_token={d.upload_token}")
            return

        d = s.get(Device, args.device_id)
        with _client(d) as c:
            if args.cmd == "provision":
                print(json.dumps(provision(s, d, c), indent=2, ensure_ascii=False))
            elif args.cmd == "pull":
                print("novas marcações:", pull_logs(s, d, c))
            elif args.cmd == "status":
                print(json.dumps({"hora": c.get_time(), "uso": c.usage(),
                                  "uploader": c.uploader_status()}, indent=2))


if __name__ == "__main__":
    main()
```

---

## 6. Procedimento de arranque (por relógio)

1. **Rede do aparelho:** ligue o ES172 por cabo ou Wi-Fi; anote o IP.
2. **API key:** a doc diz que o aparelho só aceita comandos se a key coincidir com a configurada. Obtenha/defina a key pelo menu do aparelho ou pela ferramenta oficial **SDKDemoApp** (a mesma que o guia do AttendLogServer usa para configurar o URL de upload).
3. **Subir o receptor** (`uvicorn ...`).
4. **Registar o relógio:**
   ```bash
   python -m app.cli add-device --name "Recepção" --ip 192.168.1.80 --api-key <KEY>
   # -> device_id=1  upload_token=Xy7...
   ```
5. **Provisionar:**
   ```bash
   python -m app.cli provision --device-id 1
   ```
   Valida capacidades, acerta a hora, activa o envio automático e mostra `pending_count`.
6. **Carga inicial / reconciliação** (opcional, mas recomendada):
   ```bash
   python -m app.cli pull --device-id 1
   ```
7. **Monitorizar:** `python -m app.cli status --device-id 1`

> O `AttendLogServer` oficial (C#/ASP.NET) segue o mesmo modelo: regista cada dispositivo com **nome + API key**, e gera um **URL de upload por dispositivo** que é configurado no relógio. O `upload_token` deste guia cumpre exactamente esse papel.

---

## 7. Fluxo de dados (sequência)

```
Relógio ES172                         Receptor Python                    BD
    │  POST {}                              │                              │
    │ ─────────────────────────────────────►│  lê push_cursor              │
    │ ◄───────────────────────────────────── │  {"next_upload_pos": 50}     │
    │                                       │                              │
    │  POST {start_pos:50,next_pos:100,logs}│                              │
    │ ─────────────────────────────────────►│  INSERT idempotente + cursor │
    │                                       │ ────────────────────────────►│ COMMIT
    │ ◄───────────────────────────────────── │  {"next_upload_pos": 100}    │
    │   (próximo lote a partir de 100)      │                              │
```

---

## 8. Regras de ouro (derivadas da doc oficial)

| # | Regra | Origem |
|---|---|---|
| 1 | Todos os pedidos de controlo são **POST** com JSON `{mid, cmd, payload}` | Protocolo |
| 2 | `mid` ≤ 32 caracteres e a resposta repete-o — **valide-o** | Protocolo |
| 3 | `result == "Error"` ⇒ ler `payload.code` e `payload.arguments` | Protocolo |
| 4 | `interval` do uploader: inteiro **5–3600 s** | `ConfigAttendLogUploader` |
| 5 | Handshake `{}` → responder `{"next_upload_pos": N}` ou `{}` | `ConfigAttendLogUploader` |
| 6 | Cada lote deve ser respondido com `next_upload_pos` (normalmente = `next_pos`) | `ConfigAttendLogUploader` |
| 7 | Download incremental: guardar o `next_pos` anterior e usá-lo como `start_pos` | `GetAttendLog` |
| 8 | `mode` é lista separada por vírgulas de `face/fp/card/pwd` | `GetAttendLog` |
| 9 | **Bloquear** o aparelho (`LockDevice`) antes de alterar utilizadores e **desbloquear** depois | `LockDevice` |
| 10 | Em `SetUserInfo`, campos omitidos mantêm o valor; ID inexistente cria utilizador | `SetUserInfo` |
| 11 | `EraseAttendLog` apaga tudo **antes** de `end_pos` — só depois de gravar com sucesso | `EraseAttendLog` |
| 12 | `GetUserIdList` pagina com `next_page_pos`; ausência = fim | `GetUserIdList` |
| 13 | `privilege` ∈ `user`, `manager`, `admin` | `GetUserInfo/SetUserInfo` |
| 14 | `reverify_time` 0–59 min (marcações repetidas dentro desta janela são inválidas no aparelho) | `Get/SetReverifyTime` |

---

## 9. Segurança

- **Defeito de fábrica:** HTTP ligado, HTTPS desligado, e a `api_key` viaja na **query string**. Em rede não confiável, active HTTPS.
- **`SetSecurityConfig`** (parâmetros oficiais):
  ```python
  client.set_security(
      api_key="NOVA-CHAVE-FORTE",
      enable_http="yes",                      # "no" desliga o HTTP do relógio
      tls_conf={
          "enabled": "yes",                   # liga o HTTPS do relógio
          "validate_certificate": "yes",      # o relógio valida o certificado do SEU servidor no upload
          "ca_cert": "<PEM da CA>",           # CA usada para validar o seu servidor
          "device_cert": "<PEM>",             # certificado que o relógio usa no seu HTTPS
          "device_key": "<PEM>",              # chave privada correspondente
      },
  )
  ```
  ⚠️ **Mude a API key por último** e actualize `Device.api_key` logo a seguir; se perder a key, perde o canal de controlo. Teste em **um** relógio antes de replicar.
- **Receptor em HTTPS:** ponha o FastAPI atrás de Nginx/Caddy com TLS (a doc oficial indica IIS para o exemplo C#). Com `validate_certificate = "yes"`, o certificado do servidor tem de ser verificável pela `ca_cert` carregada no relógio.
- **Token de upload** longo e aleatório por dispositivo (`secrets.token_urlsafe`), nunca em logs de acesso públicos.
- **Biometria:** `GetUserInfo` devolve modelos de impressão digital/face/palma em Base64. O cliente remove-os por defeito (`with_templates=False`). Se precisar de os guardar, trate-os como dados pessoais sensíveis (confirme os requisitos da lei angolana de protecção de dados com o seu jurídico).
- **Não exponha** `/control` nem o receptor à Internet sem TLS e filtragem de IP.

---

## 10. Testes

### 10.1 Simular o relógio com `curl`

```bash
TOKEN=<upload_token>

# Handshake (primeira vez devolve {} ; depois devolve a posição guardada)
curl -s -X POST http://localhost:8000/deli/upload/$TOKEN -d '{}'

# Lote
curl -s -X POST http://localhost:8000/deli/upload/$TOKEN -H 'Content-Type: application/json' -d '{
  "start_pos": 0, "next_pos": 2,
  "logs": [
    {"user_id":"1","time":"2026-10-21T08:10:05","mode":"face"},
    {"user_id":"2","time":"2026-10-21T08:11:40","mode":"card,fp"}
  ]}'
# -> {"next_upload_pos":2}
# Repetir o mesmo lote NÃO duplica registos.
```

### 10.2 `tests/test_deli.py`

```python
# FILE: tests/test_deli.py
import json, os, tempfile
os.environ["DATABASE_URL"] = f"sqlite:///{tempfile.mkdtemp()}/t.db"

import httpx
from fastapi.testclient import TestClient
from sqlalchemy import select, func

from app.db import AttendLog, Device, SessionLocal, init_db
from app.deli_client import DeliClient, DeliError
from app.receiver import app
from app.sync import pull_logs

init_db()


def _device():
    with SessionLocal() as s:
        d = Device(name="t", ip="10.0.0.9", api_key="k")
        s.add(d); s.commit()
        return d.id, d.upload_token


def _count(dev_id):
    with SessionLocal() as s:
        return s.scalar(select(func.count()).select_from(AttendLog).where(AttendLog.device_id == dev_id))


def test_push_flow_is_idempotent():
    dev_id, token = _device()
    with TestClient(app) as c:
        url = f"/deli/upload/{token}"
        assert c.post(url, content="{}").json() == {}                 # 1.º handshake
        batch = {"start_pos": 0, "next_pos": 2, "logs": [
            {"user_id": "1", "time": "2026-10-21T08:10:05", "mode": "face "},
            {"user_id": "2", "time": "2026-10-21T08:11:40", "mode": "card,fp"}]}
        assert c.post(url, json=batch).json() == {"next_upload_pos": 2}
        assert c.post(url, json=batch).json() == {"next_upload_pos": 2}  # reenvio
        assert c.post(url, content="{}").json() == {"next_upload_pos": 2}  # handshake retoma
        assert c.post("/deli/upload/errado", content="{}").status_code == 404
    assert _count(dev_id) == 2


def test_timezone_conversion():
    dev_id, token = _device()
    with TestClient(app) as c:
        c.post(f"/deli/upload/{token}", json={"start_pos": 0, "next_pos": 1, "logs": [
            {"user_id": "1", "time": "2026-10-21T08:00:00", "mode": "fp"}]})
    with SessionLocal() as s:
        row = s.scalar(select(AttendLog).where(AttendLog.device_id == dev_id))
        assert row.punched_at.hour == 8 and row.punched_at_utc.hour == 7   # Africa/Luanda = UTC+1


def test_client_error_and_pull():
    pages = {0: {"start_pos": 0, "next_pos": 2, "logs": [
                {"user_id": "7", "time": "2026-10-21T09:00:00", "mode": "pwd"},
                {"user_id": "8", "time": "2026-10-21T09:01:00", "mode": "face"}]},
             2: {"start_pos": 2, "next_pos": 2, "logs": []}}

    def handler(req: httpx.Request):
        body = json.loads(req.content)
        assert req.url.params["api_key"] == "k" and len(body["mid"]) <= 32
        if body["cmd"] == "GetAttendLog":
            pos = body["payload"].get("start_pos", 0)
            return httpx.Response(200, json={"mid": body["mid"], "result": "AttendLog", "payload": pages[pos]})
        return httpx.Response(200, json={"mid": body["mid"], "result": "Error",
                                         "payload": {"code": "user_id_not_exists", "arguments": [12]}})

    client = DeliClient("10.0.0.9", "k", transport=httpx.MockTransport(handler))
    try:
        client.get_user("12")
        assert False
    except DeliError as e:
        assert e.code == "user_id_not_exists" and e.arguments == [12]

    dev_id, _ = _device()
    with SessionLocal() as s:
        d = s.get(Device, dev_id)
        assert pull_logs(s, d, client) == 2
        assert pull_logs(s, d, client) == 0                            # incremental/idempotente
        assert d.pull_cursor == 2
```

```bash
pytest -q
```

---

## 11. Mapa de comandos oficiais usados neste guia

| Comando | Resposta (`result`) | Uso neste projecto |
|---|---|---|
| `GetVersionInfo` | `VersionInfo` | Diagnóstico/inventário |
| `GetDeviceCapabilities` | `DeviceCapabilities` | **Confirmar o que o seu ES172 suporta** (ethernet, wifi, face, fingerprint, palm, card, password, access_control…) |
| `GetDeviceUid` | `DeviceUid` | Identificar o aparelho de forma única (8 bytes hex) |
| `GetCapacityLimit` / `GetCurrentUsage` | `CapacityLimit` / `CurrentUsage` | Capacidade e ocupação (utilizadores, marcações) |
| `GetDeviceTime` / `SetDeviceTime` | `DeviceTime` / `Success` | Sincronização de hora |
| `ConfigAttendLogUploader` | `Success` | Activar PUSH |
| `GetAttendLogUploaderStatus` | `AttendLogUploaderStatus` | `status` (active/inactive) e `pending_count` |
| `GetAttendLog` | `AttendLog` | PULL incremental |
| `EraseAttendLog` | `Success` | Libertar memória (opcional, ver §12) |
| `GetUserIdList` / `GetUserInfo` | `UserIdList` / `UserInfo` | Listar/ler utilizadores |
| `SetUserInfo` / `DeleteUserInfo` | `Success` | Criar/editar/apagar utilizadores |
| `LockDevice` | `Success` | Proteger alterações de utilizadores |
| `SetSecurityConfig` | `Success` | API key, HTTP/HTTPS, certificados |
| `GetNetworkConfig` / `SetNetworkConfig` | `NetworkConfig` / `Success` | IP/DHCP/Wi-Fi do aparelho |
| `BeginEnroll*` / `QueryJobStatus` / `CancelJob` | `JobCreated` / `JobStatus` | Registo remoto de face/digital/cartão/palma (extensão futura) |

Fora do escopo deste guia (existem na doc, mas não são necessários para obter marcações): campainha, volume, modo de verificação, turnos, controlo de acessos, departamentos, `DeviceControl` (**cuidado:** `ClearAllData`/`ClearUsers` são destrutivos).

---

## 12. Pontos que a documentação NÃO define (validar no aparelho)

A documentação oficial é clara no fluxo, mas deixa lacunas. Valide cada uma no seu ES172 antes de produção:

1. **Compatibilidade exacta do ES172.** Os documentos não nomeiam o modelo; descrevem o protocolo genérico dos terminais Deli. Use `GetDeviceCapabilities` e `GetVersionInfo` para confirmar. Comandos não suportados devem devolver `Error`.
2. **Fuso horário.** O campo `time` é ISO 8601 **sem fuso**. O código assume o fuso configurado em `Device.timezone` (`Africa/Luanda`, UTC+1). Confirme com `GetDeviceTime`.
3. **Porta do aparelho.** A doc só mostra `http(s)://<IP>/control`; assumem-se 80/443. Se a SDKDemoApp mostrar outra porta, use `--port`.
4. **Comportamento em erro do servidor.** A doc não diz o que o relógio faz se o seu endpoint devolver HTTP 5xx ou não responder. O código devolve erro **sem avançar o cursor**, esperando novo envio. Confirme com um teste (desligue o receptor, marque, volte a ligar).
5. **Posições após `EraseAttendLog`.** A doc não diz se `next_pos`/`start_pos` reiniciam depois de apagar. Por isso o código deduplica por `(dispositivo, utilizador, hora)` em vez de depender só da posição, e **não apaga marcações por defeito**. Só chame `erase_attend_log(end_pos)` depois de confirmar o comportamento num teste.
6. **Fim da paginação em `GetAttendLog`.** A doc não descreve a página final; o código pára quando não há `logs` ou `next_pos` não avança.
7. **Tamanho de página.** Dependente do modelo ("e.g. 100" para marcações, "e.g. 50" para IDs). Não assuma o valor.
8. **Mesma posição para push e pull?** A doc não afirma que `next_pos` do upload e do `GetAttendLog` partilham a mesma numeração; por isso há dois cursores separados e a deduplicação cobre a sobreposição.
9. **Erros de digitação na doc** (já tratados no código): `"mode": "face "` com espaço no fim; `device_key ` com espaço no fim em `SetSecurityConfig`; `BeginEnrollFp` vs. `BeginEnrollFP` (teste qual o aparelho aceita); alguns exemplos de resposta JSON estão incompletos.
10. **Um pedido de cada vez.** A doc não fala de concorrência no `/control`; serialize os comandos por relógio (fila ou lock por `device_id`).

---

## 13. Checklist de produção

- [ ] `GetDeviceCapabilities` confirma `ethernet`/`wifi` no seu ES172
- [ ] IP fixo/reserva DHCP no relógio e no servidor
- [ ] Hora do relógio acertada (`SetDeviceTime`) e fuso confirmado
- [ ] `ConfigAttendLogUploader` activo; `GetAttendLogUploaderStatus` → `active`
- [ ] Handshake `{}` testado (devolve `{}` na 1.ª vez e a posição guardada depois)
- [ ] Teste de falha: servidor em baixo → `pending_count` sobe → após restabelecer, sem perdas nem duplicados
- [ ] Job periódico de `pull_logs` (ex.: de hora a hora) como rede de segurança
- [ ] Alerta se `last_seen_at` ficar parado (ex.: > 3× `interval`) ou `pending_count` crescer
- [ ] HTTPS no receptor + `validate_certificate` testado
- [ ] API key alterada e guardada em local seguro
- [ ] Backups da BD e política de retenção definidas
- [ ] Biometria não guardada fora do relógio sem necessidade e base legal

---

## 14. Fontes

1. *DELI offline SDK protocol* — 1-25-2025 (`DELI_Offline_SDK_Protocol.docx`)
2. *AttendLogServer Sample Program Usage Guide* (`AttendLogServer_Sample_Program_Usage_Guide.docx`) — exemplo oficial C#/ASP.NET: registo de dispositivos (nome + API key), URL de upload por dispositivo, configuração via SDKDemoApp, consulta em "Attendance Logs", HTTPS via IIS.
