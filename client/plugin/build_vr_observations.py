"""Build the optional VR observation quest and its single script, outside the base release."""
import argparse
import struct
import subprocess
import tempfile
from pathlib import Path

from build_gameplay import group, record, sub
from build_wait_script import COMPILER_SHA256, ROOT, digest

NAME = 'SYNTHVRObservations'
# Keep the optional pair tied to the reviewed source and canonical compiler output.
SOURCE_SHA256 = 'be2b13ff8fbea7f1ddda45cbcf17d65d3929e7f345c2e37867b4dc7e9af37b3c'
PEX_SHA256 = 'c92e66a3156afd16b39aec705a945f58a84f1c73e9608c8a6ecd57cb18c885ec'
ESP_SHA256 = 'e89e7b510b65482a893ff2fdcf6069daab620e210705c4efb4492f757317f599'


def quest_plugin():
    header = sub('HEDR', struct.pack('<fII', 0.95, 2, 0x801))
    header += sub('CNAM', b'Dwemer Dynamics\0') + sub('MAST', b'Fallout4.esm\0') + sub('DATA', bytes(8))
    # Start enabled, no stages, aliases, fragments, conditions or overrides.
    vmad = struct.pack('<HHHH', 6, 2, 1, len(NAME)) + NAME.encode() + bytes(3)
    quest = sub('EDID', NAME.encode() + b'\0') + sub('VMAD', vmad)
    quest += sub('DNAM', struct.pack('<HBBfI', 1, 0, 0, 0.0, 0)) + sub('NEXT') + sub('ANAM', bytes(4))
    return record('TES4', 0, header) + group(b'QUST', 0, record('QUST', 0x01000800, quest))


def compile_script(compiler, imports):
    # Caprica 0.1.5 cannot parse dotted remote event declarations. Emit the VM's ::remote_Class_Event
    # names in the string table only, preserving lengths, indices and all instructions.
    with tempfile.TemporaryDirectory() as tmp:
        stage = Path(tmp)
        source = ROOT / 'papyrus/Source'
        (stage / 'empty.cfg').write_bytes(b'')
        subprocess.run([str(compiler.resolve()), '--import', str(imports.resolve()), '--flags',
                        str(source / 'SYNTHNative.flg'), '--output', tmp, '--config-file', str(stage / 'empty.cfg'),
                        '--enable-debug-info=false', '--enable-language-extensions=false',
                        '--enable-speculative-syntax=false', '--champollion-compat=false', '--all-warnings-as-errors',
                        str(source / (NAME + '.psc'))], cwd=tmp, check=True, timeout=60)
        data = (stage / (NAME + '.pex')).read_bytes()
    if data[:8] != bytes.fromhex('dec057fa03090200'):
        raise ValueError('Expected Fallout 4 PEX')
    offset = 16
    for _ in range(3):
        offset += 2 + struct.unpack_from('<H', data, offset)[0]
    result = bytearray(data[:8] + bytes(8) + struct.pack('<H', len(NAME)+4) + NAME.encode() + b'.psc' + bytes(4))
    count = struct.unpack_from('<H', data, offset)[0]
    result += data[offset:offset+2]
    offset += 2
    expected = {b'XXremote_Quest_OnStageSet', b'XXremote_Actor_OnPlayerLoadGame', b'XXremote_ObjectReference_OnRead'}
    for _ in range(count):
        size = struct.unpack_from('<H', data, offset)[0]
        value = data[offset+2:offset+2+size]
        if value in expected:
            expected.remove(value)
            value = b'::' + value[2:]
        result += struct.pack('<H', size) + value
        offset += size + 2
    if expected:
        raise ValueError('Missing remote handlers')
    return bytes(result) + data[offset:]


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--compiler', type=Path, required=True)
    parser.add_argument('--imports', type=Path, required=True)
    args = parser.parse_args()
    if digest(args.compiler.read_bytes()) != COMPILER_SHA256:
        raise ValueError('Expected pinned Caprica 0.1.5')
    source = ROOT / 'papyrus/Source' / (NAME + '.psc')
    if digest(source.read_bytes().replace(b'\r\n', b'\n')) != SOURCE_SHA256:
        raise ValueError('Unreviewed observation source')
    script = compile_script(args.compiler, args.imports)
    if script != compile_script(args.compiler, args.imports):
        raise ValueError('Non-reproducible script')
    plugin = quest_plugin()
    if digest(script) != PEX_SHA256 or digest(plugin) != ESP_SHA256:
        raise ValueError('Unexpected VR observation assets')
    output = ROOT / 'out/vr-observations/Data'
    (output / 'Scripts').mkdir(parents=True, exist_ok=True)
    for path, data in ((output / 'Scripts' / (NAME + '.pex'), script), (output / (NAME + '.esp'), plugin)):
        path.write_bytes(data)
        if path.read_bytes() != data:
            raise ValueError(f'VR observer output mismatch: {path}')
    print('VR observer PEX', digest(script), 'ESP', digest(plugin))
