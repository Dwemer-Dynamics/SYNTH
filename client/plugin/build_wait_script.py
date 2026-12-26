"""Compile the owned controller for flat or VR twice with the pinned compiler and local game imports."""
import argparse
import hashlib
import json
import re
import struct
import subprocess
import sys
import tempfile
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'scripts'))
from verify_papyrus_pex import COMPILER_SHA256, COMPILER_RELEASE

ROOT = Path(__file__).resolve().parents[1]
FILES = ('Data/Scripts/SYNTHWait.pex', 'Data/Scripts/Source/User/SYNTHWait.psc',
         'Papyrus/wait-build-manifest.json', 'Papyrus/SYNTHWait.flg')


def digest(data):
    return hashlib.sha256(data).hexdigest()


def controller_source(vr=False):
    """VR binds orders, the confirmed inventory controller and its NPC actions. Never ship unrelated unbound entry points."""
    source = (ROOT / 'papyrus/Source/SYNTHWait.psc').read_bytes()
    if not vr:
        return source + (ROOT / 'papyrus/Source/FlatRoom.psc.inc').read_bytes()
    start = source.index(b'; Companion orders (SYNTH_OrderOwnership')
    end = source.index(b'EndFunction', source.index(b'Function ResetOrdersByFormId(', start))
    orders = source[start:end] + b'EndFunction\n'
    callback = orders.index(b'    FinishedOrder(ticket, success)', orders.index(b'Function ResetOrdersByFormId('))
    orders = orders[:callback] + b'    ObservedOrder(ticket, 0, ResetVrWait(ticket), 0)\n' + orders[callback:]
    wait = (ROOT / 'papyrus/Source/VrWait.psc.inc').read_bytes().replace(b'\r\n', b'\n')
    reset = b'Function ResetOrdersByFormId(String ticket) Global'
    orders = orders.replace(reset, reset + b'\n    VrInventoryReceiptReady(ticket)')
    inventory = (ROOT / 'papyrus/Source/VrInventory.psc.inc').read_bytes().replace(b'\r\n', b'\n')
    # The VR NPC actions (VrNpcAction): the owned NPC action block including SleepByFormIds,
    # plus TravelByFormIds (action.bring_npc). ObserveRoom (FlatRoom.psc.inc) stays flat-only.
    npc = source[source.index(b'; Owned NPC actions'):source.index(b'; A meeting with the player')]
    travel = source[source.index(b'; NPC editor moves (npc.travel)'):source.index(b'; Create Character (character.spawn')]
    # Attack ([VRContext] CombatAwareness): the flat block, which owns no wait alias.
    attack = source[source.index(b'; Bounded action wrapper'):source.index(b'; Conversation navigation has separate')]
    return source.splitlines()[0] + b'\n\n' + orders + b'\n' + wait + b'\n' + inventory + b'\n' + npc + b'\n' + travel + b'\n' + attack


def canonical(data, vr=False):
    """Normalize only PEX header metadata; validate bounded FO4/script identity, not game behavior."""
    if not 64 <= len(data) <= 131072 or data[:8] != bytes.fromhex('dec057fa03090200'):
        raise ValueError('invalid Fallout 4 wait PEX')
    offset = 16
    def string():
        nonlocal offset
        size = struct.unpack_from('<H', data, offset)[0]
        offset += 2
        value = data[offset:offset + size].decode('utf-8')
        offset += size
        if offset > len(data) or '\0' in value:
            raise ValueError('invalid PEX string')
        return value
    source, user, machine = string(), string(), string()
    if source.replace('\\', '/').split('/')[-1] != 'SYNTHWait.psc':
        raise ValueError('wrong wait script identity')
    body_start = offset
    count = struct.unpack_from('<H', data, offset)[0]
    offset += 2
    strings = [string() for _ in range(count)]
    # Debug is disabled, then user flags precede one script object.
    if data[offset] != 0:
        raise ValueError('unexpected debug info')
    offset += 1
    flags = struct.unpack_from('<H', data, offset)[0]
    offset += 2 + flags * 3
    objects, name = struct.unpack_from('<HH', data, offset)
    if objects != 1 or name >= len(strings) or strings[name].lower() != 'synthwait':
        raise ValueError('unowned executable script')
    required = {'CurrentOrder', 'FinishedOrder', 'ObservedOrder', 'OrderByFormIds', 'ResetOrdersByFormId'}
    if vr:
        required |= {'VrWaitByFormIds', 'ResetVrWait', 'VrInventoryReceiptReady', 'ClaimVrInventory', 'FinishedVrInventory', 'VrInventoryByFormIds'}
        required |= {'CurrentNpcAction', 'FinishedNpcAction', 'ComeCloserByFormId', 'MoveToActorByFormIds', 'SurrenderByFormId',
            'ReturnHomeByFormIds', 'SleepByFormIds', 'MakeFollowerByFormId', 'PickupByFormIds',
            'CurrentTravel', 'FinishedTravel', 'TravelByFormIds'}
        required |= {'CurrentAttack', 'FinishedAttack', 'AttackByFormIds'}
    else:
        required |= {'Current', 'Finished', 'Observed', 'Apply', 'Reset', 'ApplyByFormIds', 'ResetByFormId',
            'RefreshByFormIds', 'HoldActor', 'ReleaseRestraint', 'ReleaseByFormIds', 'ObserveWaitState', 'CurrentAttack', 'FinishedAttack', 'AttackByFormIds',
            'CurrentApproach', 'FinishedApproach', 'ObservedApproach', 'ApproachByFormIds', 'ResetApproachByFormId', 'ApproachSameArea', 'CurrentVisit', 'FinishedVisit', 'ObservedVisit',
            'VisitByFormIds', 'ResetVisitByFormId', 'CurrentSchedule', 'FinishedSchedule', 'ScheduleByFormIds', 'CurrentGiftMenu', 'FinishedGiftMenu', 'GiftMenuByFormIds',
            'CurrentNpcAction', 'FinishedNpcAction', 'ComeCloserByFormId', 'MoveToActorByFormIds', 'SurrenderByFormId', 'ReturnHomeByFormIds',
            'SleepByFormIds', 'MakeFollowerByFormId', 'PickupByFormIds', 'MeetArriveByFormIds', 'CurrentTravel',
            'FinishedTravel', 'TravelByFormIds', 'GestureByFormIds', 'RoomWatch', 'ObserveRoom', 'CurrentCreation', 'FinishedCreation',
            'CreateCharacterAtMarker', 'TravelCreatedCharacter', 'CurrentCreationStep', 'FinishedCreationStep', 'SetCharacterDispositionByFormIds',
            'FinishedSettlementMove', 'SendToSettlementByFormIds'}
    if not required.issubset(strings) or (vr and 'ApplyByFormIds' in strings):
        raise ValueError('missing wait entry points')
    header = data[:8] + bytes(8)
    for text in ('SYNTHWait.psc', '', ''):
        encoded = text.encode()
        header += struct.pack('<H', len(encoded)) + encoded
    return header + data[body_start:]


def verify_wait_bundle(pex, manifest, source, flags, vr=False):
    if len(manifest) > 65536 or len(source) > 65536 or len(flags) > 4096:
        raise ValueError('oversized wait bundle')
    if source != controller_source(vr) or flags != (ROOT / 'papyrus/Source/SYNTHNative.flg').read_bytes():
        raise ValueError('wait source is stale or unowned')
    record = json.loads(manifest)
    expected = {'schema': 'synth.wait.build.v1', 'compiler_release': COMPILER_RELEASE,
                'compiler_sha256': COMPILER_SHA256, 'source_sha256': digest(source),
                'flags_sha256': digest(flags), 'pex_sha256': digest(pex),
                'isolated_compiles': 2, 'gameplay_verified': False}
    if not isinstance(record, dict) or set(record) != set(expected) | {'imports'} or any(type(record[k]) is not type(v) or record[k] != v for k, v in expected.items()):
        raise ValueError('wait build provenance mismatch')
    imports = record['imports']
    if not isinstance(imports, dict) or not 1 <= len(imports) <= 256:
        raise ValueError('invalid wait imports')
    for name, value in imports.items():
        if not re.fullmatch(r'[a-z0-9_]+\.pex', name) or name.startswith('synth') or not isinstance(value, str) or not re.fullmatch(r'[0-9a-f]{64}', value):
            raise ValueError('unowned wait import')
    if canonical(pex, vr) != pex:
        raise ValueError('noncanonical wait PEX')


def build(compiler, imports, output, vr=False):
    if digest(compiler.read_bytes()) != COMPILER_SHA256:
        raise ValueError('compiler is not pinned Caprica v0.1.5')
    source = controller_source(vr)
    flags = (ROOT / 'papyrus/Source/SYNTHNative.flg').read_bytes()
    dependencies = {}
    for path in imports.iterdir():
        if not path.is_file() or path.is_symlink() or path.suffix.lower() != '.pex' or not 8 <= path.stat().st_size <= 2097152:
            raise ValueError('invalid binary import')
        data = path.read_bytes()
        if data[:8] != bytes.fromhex('dec057fa03090200') or path.name.lower().startswith('synth'):
            raise ValueError('imports must be original game/SDK scripts')
        dependencies[path.name.lower()] = data
    if len(dependencies) > 256 or sum(map(len, dependencies.values())) > 33554432:
        raise ValueError('excessive imports')
    results = []
    for _ in range(2):
        with tempfile.TemporaryDirectory(prefix='synth-wait-') as temporary:
            stage = Path(temporary)
            (stage / 'imports').mkdir()
            (stage / 'output').mkdir()
            (stage / 'SYNTHWait.psc').write_bytes(source)
            (stage / 'SYNTHWait.flg').write_bytes(flags)
            (stage / 'empty.cfg').write_bytes(b'')
            for name, data in dependencies.items():
                (stage / 'imports' / name).write_bytes(data)
            command = [str(compiler.resolve()), '--import', str(stage / 'imports'), '--flags', str(stage / 'SYNTHWait.flg'),
                       '--output', str(stage / 'output'), '--config-file', str(stage / 'empty.cfg'),
                       '--enable-debug-info=false', '--enable-language-extensions=false', '--enable-speculative-syntax=false',
                       '--champollion-compat=false', '--all-warnings-as-errors', str(stage / 'SYNTHWait.psc')]
            result = subprocess.run(command, cwd=stage, capture_output=True, text=True, timeout=60)
            log = result.stdout + result.stderr
            if result.returncode or 'error' in log.lower() or 'failed' in log.lower():
                raise ValueError('wait compile failed: ' + log)
            results.append(canonical((stage / 'output/SYNTHWait.pex').read_bytes(), vr))
    if results[0] != results[1]:
        raise ValueError('wait compiles are not reproducible')
    manifest = {'schema': 'synth.wait.build.v1', 'compiler_release': COMPILER_RELEASE,
                'compiler_sha256': COMPILER_SHA256, 'source_sha256': digest(source), 'flags_sha256': digest(flags),
                'pex_sha256': digest(results[0]), 'isolated_compiles': 2, 'gameplay_verified': False,
                'imports': {name: digest(data) for name, data in sorted(dependencies.items())}}
    receipt = (json.dumps(manifest, indent=2, sort_keys=True) + '\n').encode()
    verify_wait_bundle(results[0], receipt, source, flags, vr)
    output.mkdir(parents=True, exist_ok=True)
    (output / 'SYNTHWait.pex').write_bytes(results[0])
    (output / 'wait-build-manifest.json').write_bytes(receipt)
    print('Wait PEX: two identical canonical compiles, SHA256 ' + digest(results[0]))


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--compiler', type=Path, required=True)
    parser.add_argument('--imports', type=Path, required=True)
    parser.add_argument('--output', type=Path)
    parser.add_argument('--vr', action='store_true')
    args = parser.parse_args()
    build(args.compiler, args.imports,
          args.output or ROOT / ('out/vr-orders' if args.vr else 'out/wait-papyrus'), args.vr)
