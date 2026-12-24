"""Author SYNTH's original owned Wait packages, saved aliases and legacy records."""
from pathlib import Path
import argparse
import json
import struct

# Record version 131 uses month 0 for Any (the encoding changed at version 122).
# Pre-122 vanilla records use FF; copying that byte into modern records disables the schedule.
PLUGIN_NAME = 'SYNTH.esp'
WAIT_FORM = 0x01000800
WAIT_TEMPLATE = 0x00002CB1  # Fallout4.esm: Sandbox, public inputs verified against the master.
OWNED_WAIT_TEMPLATE = 0x001A32D6  # Fallout4.esm: ordinary Wait, public Bool/Float inputs audited in the master.
WAIT_SLOTS = 256
WAIT_QUEST = 0x01000801
WAIT_QUEST_PRIORITY = 100  # QUEST_DATA::priority is signed int8; 0xFF would become -1.
MARKER_CELL = 0x01000802
MARKER_BASE = 0x01000803
PACKAGE_BASE = 0x01000900
MARKER_FIRST = 0x01000A00
APPROACH_QUEST = 0x01000B00
APPROACH_PACKAGE_FIRST = 0x01000B10
APPROACH_SLOTS = 8
FOLLOW_TEMPLATE = 0x01000B20  # Original unconditional Follow procedure, audited public five-input layout.
VISIT_QUEST = 0x01000B30
VISIT_PACKAGE_FIRST = 0x01000B40
SCHEDULE_QUEST = 0x01000B50
SCHEDULE_ROUTE = 0x01000B51
SCHEDULE_WORK = 0x01000B52
FOLLOW_MIN_RADIUS = 128
FOLLOW_MAX_RADIUS = 192
# Companion orders (Follow / Take a Seat). New range; earlier records keep their FormIDs.
ORDER_QUEST = 0x01000C00
ORDER_FOLLOW_FIRST = 0x01000C10
ORDER_SIT_FIRST = 0x01000C20
ORDER_SLOTS = 4
# Additive order slots 4..19 (16 extra slots -> 20 total) placed after the creator range so no earlier FormID moves.
ORDER_EXTRA_SLOTS = 16
ORDER_TOTAL_SLOTS = ORDER_SLOTS + ORDER_EXTRA_SLOTS
ORDER_EXTRA_QUEST = 0x01000E00
ORDER_EXTRA_FOLLOW_FIRST = 0x01000E10
ORDER_EXTRA_SIT_FIRST = 0x01000E20
ORDER_EXTRA_PACE_FIRST = 0x01000E30
ORDER_EXTRA_FOLLOW_ACTOR_FIRST = 0x01000E60
# Physical NPC diary template BOOK record (flat-only runtime feature).
DIARY_BOOK_TEMPLATE = 0x01000F00
# Set pace (walk, jog, run) for a Follow order: per slot one more Follow package per pace, after 0xC23.
# PKDT byte 6 is the preferred speed (CommonLibF4 PACKAGE_DATA::maxSpeed): 0 walk, 1 jog, 2 run, as Fallout4.esm uses it
# (RECampLC01JulesPostSandboxWalk 0, REObjectKMK02TravelAndGuardObjectJog 1, RECampLC01JulesPostSandboxRun 2), and the
# general flag 0x2000 (Preferred Speed) makes the engine use it; 1209 of 1270 master packages with that flag use 0-2.
ORDER_PACE_FIRST = 0x01000C30
ORDER_PACES = (('Walk', 0), ('Jog', 1), ('Run', 2))
PREFERRED_SPEED_FLAG = 0x2000
# Follow a named nearby actor: per slot one Follow package after the pace range (0xC3B). Its target is the slot's
# OrderFollowTarget alias (PTDA type 4), held by the order quest beside the OrderFollowActor alias that runs it.
ORDER_FOLLOW_ACTOR_FIRST = 0x01000C40
ORDER_ALIAS_KINDS = 3 + len(ORDER_PACES) + 2  # follow, sit, seat, one per pace, follow-actor, follow-target.
ORDER_FOLLOW_TARGET_ALIAS = (ORDER_ALIAS_KINDS - 1) * ORDER_SLOTS
PLAYER_REF = 0x00000014
# Fallout4.esm 'Sit' (0x3896): Sequence of Sit, then Sit+Wait+Eat. Public inputs, read from the master:
# 0 Sit Target (SingleRef), 1 ActualSeconds, 2 StopMovement, 4 Eat?, 6 Food Object, 8 Create Fake Food?.
SIT_TEMPLATE = 0x00003896
# Create Character bases: per face donor of server/resources/creator.json (sorted by key) three bases, normal,
# protected and essential, that take only Traits (race, sex, face, body, voice) from the Fallout4.esm donor, as
# Fallout4.esm's own POICorpseMale does (TPLT and TPTA[0] = donor, template flags 0x0001). No factions, packages,
# inventory, outfit or scripts: the placement adds the recipe's items and disposition.
CREATOR_FIRST = 0x01000D00
CREATOR_FACES = Path(__file__).resolve().parents[2] / 'server/resources/creator.json'
CREATOR_PROTECTION = (0, 0x800, 0x2)  # ACBS flags: normal, protected, essential
CREATOR_RACES = {'Human': 0x00013746, 'Ghoul': 0x000EAFB6}  # Fallout4.esm HumanRace, GhoulRace
CREATOR_VOICES = {('Human', 'Male'): 0x00013AD2, ('Human', 'Female'): 0x00013ADD,  # MaleEvenToned, FemaleEvenToned
                  ('Ghoul', 'Male'): 0x00023321, ('Ghoul', 'Female'): 0x00023322}  # MaleGhoul, FemaleGhoul
CREATOR_CLASS = 0x0001326B  # Fallout4.esm Citizen


def sub(tag, data=b''):
    return tag.encode('ascii') + struct.pack('<H', len(data)) + data


def record(tag, form, data, flags=0):
    return struct.pack('<4sIIIIHH', tag.encode(), len(data), flags, form, 0, 131, 0) + data


def build_package(form=WAIT_FORM, marker=None):
    """Live aliases use ordinary Wait; local 800 is migration-only."""
    package = sub('EDID', (f'SYNTH_WaitHere_{form & 0xFFFFFF:06X}\0').encode())
    if marker is not None:
        # Ordinary Wait, not the combat HoldPosition template. Keep the existing
        # owned flags and ordinary Interrupt Override (0); native ownership bounds its lifetime.
        package += sub('PKDT', struct.pack('<IBBBBHH', 0x100004, 18, 0, 0, 0, 0, 0))
        package += sub('PSDT', bytes.fromhex('00ff00ffff00000000000000'))
        package += sub('PKCU', struct.pack('<III', 2, OWNED_WAIT_TEMPLATE, 2))
        # Public inputs 10=False and 11=ActualSeconds match the normal vanilla wrapper.
        # No Location/marker or target input is needed by this Wait procedure.
        package += sub('ANAM', b'Bool\0') + sub('CNAM', b'\0')
        package += sub('ANAM', b'Float\0') + sub('CNAM', struct.pack('<f', 0.0))
        package += sub('UNAM', b'\x0a') + sub('UNAM', b'\x0b') + sub('XNAM', b'\x0c')
        for event in ('POBA', 'POEA', 'POCA'):
            package += sub(event) + sub('INAM', bytes(4)) + sub('PDTO', bytes(8))
        return record('PACK', form, package)
    return build_sandbox(form, package)


def build_sandbox(form, package):
    """Keep the migration record byte-identical. Work permits idle markers, sitting and wandering."""
    work = form == SCHEDULE_WORK
    package += sub('PKDT', struct.pack('<IBBBBHH', 0 if work else 0x100004, 18, 0, 0, 0, 0, 0))
    package += sub('PSDT', bytes.fromhex('00ff00ffff00000000000000'))
    if work:
        package += sub('QNAM', struct.pack('<I', SCHEDULE_QUEST))
    package += sub('PKCU', struct.pack('<III', 15, WAIT_TEMPLATE, 7))
    # Preserve the migration record's original Near Package Start/radius64 input.
    package += sub('ANAM', b'Location\0') + sub('PLDT', struct.pack('<iiii', 2, 0, 256 if work else 64, 0))
    # Unlock doors, eating, sleeping, conversation, idle markers, sitting, special furniture,
    # wandering and preferred-path wandering, in public input order.
    for index in range(9):
        package += sub('ANAM', b'Bool\0') + sub('CNAM', bytes([work and index in (4, 5, 7)]))
    package += sub('ANAM', b'Float\0') + sub('CNAM', struct.pack('<f', 50.0))  # Default energy
    for _ in range(2):  # Owned refs only; prefer preferred path.
        package += sub('ANAM', b'Bool\0') + sub('CNAM', b'\0')
    package += sub('ANAM', b'TargetSelector\0') + sub('PTDA', struct.pack('<iii', 2, 0, 0))
    package += sub('ANAM', b'Float\0') + sub('CNAM', struct.pack('<f', 150.0))
    for index in (2, 12, 5, 6, 7, 8, 9, 14, 10, 22, 18, 20, 16, 24, 26):
        package += sub('UNAM', bytes([index]))
    package += sub('XNAM', b'\x1b')
    for marker in ('POBA', 'POEA', 'POCA'):
        package += sub(marker) + sub('INAM', bytes(4)) + sub('PDTO', bytes(8))
    return record('PACK', form, package)


def follow_inputs(target):
    data = sub('ANAM', b'SingleRef\0') + sub('PTDA', struct.pack('<iii', *target))
    for radius in (FOLLOW_MIN_RADIUS, FOLLOW_MAX_RADIUS):
        data += sub('ANAM', b'Float\0') + sub('CNAM', struct.pack('<f', radius))
    for enabled in (True, False):
        data += sub('ANAM', b'Bool\0') + sub('CNAM', bytes([enabled]))
    for index in (0, 1, 2, 4, 6):
        data += sub('UNAM', bytes([index]))
    return data + sub('XNAM', b'\x07')


def package_events():
    return b''.join(sub(event) + sub('INAM', bytes(4)) + sub('PDTO', bytes(8))
                    for event in ('POBA', 'POEA', 'POCA'))


def build_follow_template():
    """Original native Follow tree, without game quest conditions or teleport branches."""
    data = sub('EDID', b'SYNTH_BoundedFollowTemplate\0')
    data += sub('PKDT', struct.pack('<IBBBBHH', 0, 19, 0, 0, 0, 0, 0))
    data += sub('PSDT', bytes.fromhex('00ff00ffff00000000000000'))
    data += sub('PKCU', struct.pack('<III', 5, 0, 1))
    data += follow_inputs((0, 0, 0))  # A missing wrapper/alias never defaults to a real actor.
    data += sub('ANAM', b'Stacked\0') + sub('CITC', bytes(4))
    data += sub('PRCB', struct.pack('<II', 1, 1))  # One child; Repeat when Complete.
    data += sub('ANAM', b'Procedure\0') + sub('CITC', bytes(4))
    data += sub('PNAM', b'Follow\0') + sub('FNAM', bytes(4))  # Success does not end the package.
    for index in (0, 1, 2, 6, 6, 6):
        data += sub('PKC2', bytes([index]))
    for index, label, editable in ((0, 'ActorToFollow', 1), (1, 'MinimumDistance', 1),
                                    (2, 'MaximumDistance', 1), (4, 'Enabled', 0), (6, 'Disabled', 0)):
        data += sub('UNAM', bytes([index])) + sub('BNAM', (label + '\0').encode())
        data += sub('PNAM', struct.pack('<I', editable))
    return record('PACK', FOLLOW_TEMPLATE, data + package_events())


def build_follow_package(slot, *, visit=False):
    """Alias-owned continuous navigation; public inputs contain only the exact saved listener alias."""
    if not 0 <= slot < APPROACH_SLOTS:
        raise ValueError('invalid approach slot')
    owner = VISIT_QUEST if visit else APPROACH_QUEST
    first = VISIT_PACKAGE_FIRST if visit else APPROACH_PACKAGE_FIRST
    label = 'SYNTH_SocialVisit' if visit else 'SYNTH_ConversationApproach'
    package = sub('EDID', f'{label}{slot}\0'.encode())
    # Normal combat/scene interruption. No Must Complete, Ignore Combat, warp, or recruitment flags.
    package += sub('PKDT', struct.pack('<IBBBBHH', 0, 18, 0, int(visit), 0, 0, 0))
    package += sub('PSDT', bytes.fromhex('00ff00ffff00000000000000'))
    package += sub('QNAM', struct.pack('<I', owner))
    package += sub('PKCU', struct.pack('<III', 5, FOLLOW_TEMPLATE, 1))
    package += follow_inputs((4, APPROACH_SLOTS + slot, 0))
    return record('PACK', first + slot, package + package_events())


def build_approach_package(slot):
    return build_follow_package(slot)


def build_approach_quest(*, visit=False):
    """Separate ownership from all saved Wait aliases. The native bridge fills these aliases."""
    label = 'SYNTH_SocialVisitOwnership' if visit else 'SYNTH_ConversationApproachOwnership'
    first = VISIT_PACKAGE_FIRST if visit else APPROACH_PACKAGE_FIRST
    quest = sub('EDID', (label + '\0').encode())
    # Explicitly started, bounded optional aliases. No quest scripts or start-game flags.
    quest += sub('DNAM', struct.pack('<HBBfI', 0, 100, 0, 0.0, 0))
    quest += sub('NEXT') + sub('ANAM', struct.pack('<I', 2 * APPROACH_SLOTS))
    for slot in range(2 * APPROACH_SLOTS):
        quest += sub('ALST', struct.pack('<I', slot))
        name = f'ApproachNPC{slot}' if slot < APPROACH_SLOTS else f'ApproachListener{slot - APPROACH_SLOTS}'
        quest += sub('ALID', (name + '\0').encode())
        quest += sub('FNAM', struct.pack('<I', 0x4020A))
        if slot < APPROACH_SLOTS:
            quest += sub('ALPC', struct.pack('<I', first + slot))
        quest += sub('VTCK', bytes(4)) + sub('ALED')
    return record('QUST', VISIT_QUEST if visit else APPROACH_QUEST, quest)


def build_order_follow_package(slot, pace=None, *, extra=False):
    """Follow the player while this slot's follow alias (or, given a pace index, that pace's alias) holds the NPC."""
    slots = ORDER_EXTRA_SLOTS if extra else ORDER_SLOTS
    quest_id = ORDER_EXTRA_QUEST if extra else ORDER_QUEST
    follow_first = ORDER_EXTRA_FOLLOW_FIRST if extra else ORDER_FOLLOW_FIRST
    pace_first = ORDER_EXTRA_PACE_FIRST if extra else ORDER_PACE_FIRST
    form = follow_first + slot if pace is None else pace_first + pace * slots + slot
    label = '' if pace is None else ORDER_PACES[pace][0]
    global_slot = ORDER_SLOTS + slot if extra else slot
    package = sub('EDID', f'SYNTH_OrderFollow{label}{global_slot}\0'.encode())
    # Same flags as the approach packages: normal combat and scene interruption, no warp or recruitment.
    # A pace variant adds only the preferred speed and the flag that makes the engine use it.
    flags, speed = (0, 0) if pace is None else (PREFERRED_SPEED_FLAG, ORDER_PACES[pace][1])
    package += sub('PKDT', struct.pack('<IBBBBHH', flags, 18, 0, speed, 0, 0, 0))
    package += sub('PSDT', bytes.fromhex('00ff00ffff00000000000000'))
    package += sub('QNAM', struct.pack('<I', quest_id))
    package += sub('PKCU', struct.pack('<III', 5, FOLLOW_TEMPLATE, 1))
    package += follow_inputs((0, PLAYER_REF, 0))  # Specific reference: the player, as vanilla follow packages do.
    return record('PACK', form, package + package_events())


def build_order_sit_package(slot, *, extra=False):
    """Sit on the furniture in this slot's seat alias. Inputs copied from Fallout4.esm DN024_RaiderSit01."""
    slots = ORDER_EXTRA_SLOTS if extra else ORDER_SLOTS
    quest_id = ORDER_EXTRA_QUEST if extra else ORDER_QUEST
    sit_first = ORDER_EXTRA_SIT_FIRST if extra else ORDER_SIT_FIRST
    global_slot = ORDER_SLOTS + slot if extra else slot
    package = sub('EDID', f'SYNTH_OrderSit{global_slot}\0'.encode())
    package += sub('PKDT', struct.pack('<IBBBBHH', 0, 18, 0, 2, 0, 0xFFFF, 0))
    package += sub('PSDT', bytes.fromhex('00ff00ffff00000000000000'))  # Month 0 is Any in record version 131.
    package += sub('QNAM', struct.pack('<I', quest_id))
    package += sub('PKCU', struct.pack('<III', 6, SIT_TEMPLATE, 3))
    package += sub('ANAM', b'SingleRef\0') + sub('PTDA', struct.pack('<iii', 4, 2 * slots + slot, 0))
    package += sub('ANAM', b'Float\0') + sub('CNAM', struct.pack('<f', 0.0))
    package += sub('ANAM', b'Bool\0') + sub('CNAM', b'\0')
    package += sub('ANAM', b'Bool\0') + sub('CNAM', b'\0')  # Eat? off.
    package += sub('ANAM', b'TargetSelector\0') + sub('PTDA', struct.pack('<iii', 2, 15, 0))
    package += sub('ANAM', b'Bool\0') + sub('CNAM', b'\x01')
    for index in (0, 1, 2, 4, 6, 8):
        package += sub('UNAM', bytes([index]))
    package += sub('XNAM', b'\x03')
    return record('PACK', sit_first + slot, package + package_events())


def build_order_follow_actor_package(slot, *, extra=False):
    """Follow the actor in this slot's follow-target alias while its follow-actor alias holds the NPC."""
    slots = ORDER_EXTRA_SLOTS if extra else ORDER_SLOTS
    quest_id = ORDER_EXTRA_QUEST if extra else ORDER_QUEST
    follow_actor_first = ORDER_EXTRA_FOLLOW_ACTOR_FIRST if extra else ORDER_FOLLOW_ACTOR_FIRST
    target_alias = (ORDER_ALIAS_KINDS - 1) * slots
    global_slot = ORDER_SLOTS + slot if extra else slot
    package = sub('EDID', f'SYNTH_OrderFollowActor{global_slot}\0'.encode())
    # Same flags as the order follow packages: normal combat and scene interruption, no warp or recruitment.
    package += sub('PKDT', struct.pack('<IBBBBHH', 0, 18, 0, 0, 0, 0, 0))
    package += sub('PSDT', bytes.fromhex('00ff00ffff00000000000000'))
    package += sub('QNAM', struct.pack('<I', quest_id))
    package += sub('PKCU', struct.pack('<III', 5, FOLLOW_TEMPLATE, 1))
    package += follow_inputs((4, target_alias + slot, 0))
    return record('PACK', follow_actor_first + slot, package + package_events())


def build_order_quest(*, extra=False):
    """Per slot: a follow alias, a sit alias and the seat it sits on, then one follow alias per pace,
    then a follow-actor alias and the actor it follows. The native bridge fills them."""
    slots = ORDER_EXTRA_SLOTS if extra else ORDER_SLOTS
    quest_id = ORDER_EXTRA_QUEST if extra else ORDER_QUEST
    follow_first = ORDER_EXTRA_FOLLOW_FIRST if extra else ORDER_FOLLOW_FIRST
    sit_first = ORDER_EXTRA_SIT_FIRST if extra else ORDER_SIT_FIRST
    pace_first = ORDER_EXTRA_PACE_FIRST if extra else ORDER_PACE_FIRST
    follow_actor_first = ORDER_EXTRA_FOLLOW_ACTOR_FIRST if extra else ORDER_FOLLOW_ACTOR_FIRST
    edid = b'SYNTH_OrderOwnershipExtra\0' if extra else b'SYNTH_OrderOwnership\0'
    quest = sub('EDID', edid)
    quest += sub('DNAM', struct.pack('<HBBfI', 0, 100, 0, 0.0, 0))
    quest += sub('NEXT') + sub('ANAM', struct.pack('<I', ORDER_ALIAS_KINDS * slots))
    for alias in range(ORDER_ALIAS_KINDS * slots):
        kind, slot = divmod(alias, slots)
        global_slot = ORDER_SLOTS + slot if extra else slot
        names = ('OrderFollow', 'OrderSit', 'OrderSeat') + tuple('OrderFollow' + pace for pace, _ in ORDER_PACES) +             ('OrderFollowActor', 'OrderFollowTarget')
        reference = kind in (2, ORDER_ALIAS_KINDS - 1)  # The seat and the followed actor: any reference, no package.
        quest += sub('ALST', struct.pack('<I', alias))
        quest += sub('ALID', (names[kind] + f'{global_slot}\0').encode())
        # Actor aliases as the approach quest; reference aliases are Optional/Allow Reuse/Allow Reserved, any reference.
        quest += sub('FNAM', struct.pack('<I', 0x20A if reference else 0x4020A))
        if not reference:
            if kind < 2:
                package = (follow_first, sit_first)[kind] + slot
            elif kind < 3 + len(ORDER_PACES):
                package = pace_first + alias - 3 * slots
            else:
                package = follow_actor_first + slot
            quest += sub('ALPC', struct.pack('<I', package))
        quest += sub('VTCK', bytes(4)) + sub('ALED')
    return record('QUST', quest_id, quest)


def build_diary_book_template():
    """Original Fallout 4 BOOK template used by Physical Diaries on the flat runtime."""
    data = sub('EDID', b'SYNTH_PhysicalDiaryTemplate\0')
    data += sub('OBND', struct.pack('<6h', -6, -9, 0, 6, 8, 1))
    data += sub('FULL', b'Diary\0')
    data += sub('DESC', b'These pages are blank.\0')
    data += sub('DATA', struct.pack('<B3xIIf', 0, 0, 1, 0.5))
    data += sub('CNAM', bytes(4))
    return record('BOOK', DIARY_BOOK_TEMPLATE, data)


def group(label, kind, data):
    if isinstance(label, int):
        label = struct.pack('<I', label)
    return struct.pack('<4sI4sIII', b'GRUP', len(data) + 24, label, kind, 0, 0) + data


def schedule_records():
    """One low-priority, interruptible route and one activity, never installed together."""
    quest = sub('EDID', b'SYNTH_ScheduleOwnership\0') + sub('DNAM', struct.pack('<HBBfI', 0, 20, 0, 0.0, 0))
    quest += sub('NEXT') + sub('ANAM', struct.pack('<I', 3))
    for index, (name, package) in enumerate((('Walker', SCHEDULE_ROUTE), ('Place', None), ('Worker', SCHEDULE_WORK))):
        quest += sub('ALST', struct.pack('<I', index)) + sub('ALID', (name + '\0').encode())
        quest += sub('FNAM', struct.pack('<I', 0x4020A if package else 0x20A))
        if package:
            quest += sub('ALPC', struct.pack('<I', package))
        quest += sub('VTCK', bytes(4)) + sub('ALED')
    route = sub('EDID', b'SYNTH_ScheduleRoute\0') + sub('PKDT', struct.pack('<IBBBBHH', 0, 18, 0, 0, 0, 0, 0))
    route += sub('PSDT', bytes.fromhex('00ff00ffff00000000000000')) + sub('QNAM', struct.pack('<I', SCHEDULE_QUEST))
    route += sub('PKCU', struct.pack('<III', 5, FOLLOW_TEMPLATE, 1)) + follow_inputs((4, 1, 0))
    work = build_sandbox(SCHEDULE_WORK, sub('EDID', b'SYNTH_ScheduleWork\0'))
    return record('QUST', SCHEDULE_QUEST, quest), record('PACK', SCHEDULE_ROUTE, route + package_events()) + work


def creator_faces():
    """The face donors in catalog key order: (local donor id, race, sex). The order fixes each base's FormID."""
    faces = json.loads(CREATOR_FACES.read_text(encoding='utf-8'))['faces']
    return [(int(key, 16), race, sex) for key, (race, sex, _) in sorted(faces.items())]


def creator_records():
    """Traits-only NPC bases. Field values other than identity and Traits come from Fallout4.esm's POICorpseMale."""
    records = b''
    for index, (donor, race, sex) in enumerate(creator_faces()):
        if race not in CREATOR_RACES or not 0 < donor < 0x01000000:
            raise ValueError('unexpected creator face donor')
        for variant, protection in enumerate(CREATOR_PROTECTION):
            form = CREATOR_FIRST + index * 3 + variant
            flags = 0x10 | protection | (0x1 if sex == 'Female' else 0)  # auto-calc stats; female
            acbs = struct.pack('<IhhhhhHhH', flags, 0, 6, 0, 0, 35, 0x0001, 0, 0)
            data = sub('EDID', f'SYNTH_CreatedCharacter{form & 0xFFF:03X}\0'.encode())
            data += sub('OBND', bytes.fromhex('eafff2ff000016000e008000'))
            data += sub('ACBS', acbs) + sub('VTCK', struct.pack('<I', CREATOR_VOICES[(race, sex)]))
            data += sub('TPLT', struct.pack('<I', donor)) + sub('TPTA', struct.pack('<13I', donor, *[0] * 12))
            data += sub('RNAM', struct.pack('<I', CREATOR_RACES[race])) + sub('ATKR', struct.pack('<I', CREATOR_RACES[race]))
            # POICorpseMale's AI data with confidence Average (2) instead of Cowardly, so a created character stands its ground.
            data += sub('AIDT', bytes.fromhex('0002320300010000000000000000000000000000007a943e'))
            data += sub('CNAM', struct.pack('<I', CREATOR_CLASS)) + sub('FULL', b'Wanderer\0') + sub('DATA')
            data += sub('DNAM', bytes.fromhex('be00320000000100'))
            data += sub('NAM5', b'\xff\x00') + sub('NAM6', struct.pack('<f', 1.0)) + sub('NAM4', struct.pack('<f', 1.0))
            data += sub('NAM8', struct.pack('<I', 1))
            records += record('NPC_', form, data)
    return records


def build_plugin():
    """Keep original record identities while binding separate owned AI packages."""
    schedule, activities = schedule_records()
    creators = 3 * len(creator_faces())
    extra_order_records = 1 + (3 + len(ORDER_PACES)) * ORDER_EXTRA_SLOTS
    header = sub('HEDR', struct.pack('<fII', 1.0, 10 + 2 * WAIT_SLOTS + 2 * APPROACH_SLOTS + 1 + (3 + len(ORDER_PACES)) * ORDER_SLOTS
                                       + creators + extra_order_records + 1, (DIARY_BOOK_TEMPLATE & 0xFFFFFF) + 1))
    header += sub('CNAM', b'Dwemer Dynamics\0') + sub('SNAM', b'SYNTH owned NPC wait aliases and anchors\0')
    header += sub('MAST', b'Fallout4.esm\0') + sub('DATA', bytes(8))
    # The quest is explicitly started by the bounded script command, not a start-game quest.
    quest = sub('EDID', b'SYNTH_WaitOwnership\0')
    quest += sub('DNAM', struct.pack('<HbBfI', 0, WAIT_QUEST_PRIORITY, 0, 0.0, 0))
    quest += sub('NEXT') + sub('ANAM', struct.pack('<I', 2 * WAIT_SLOTS))
    packages = build_follow_template()
    packages += b''.join(build_approach_package(slot) for slot in range(APPROACH_SLOTS))
    packages += b''.join(build_follow_package(slot, visit=True) for slot in range(APPROACH_SLOTS))
    packages += build_package()  # Keep local 800 resolvable to release old saves' run-once instance.
    order_packages = b''.join(build_order_follow_package(slot) for slot in range(ORDER_SLOTS))
    order_packages += b''.join(build_order_sit_package(slot) for slot in range(ORDER_SLOTS))
    order_packages += b''.join(build_order_follow_package(slot, pace) for pace in range(len(ORDER_PACES)) for slot in range(ORDER_SLOTS))
    order_packages += b''.join(build_order_follow_actor_package(slot) for slot in range(ORDER_SLOTS))
    extra_order_packages = b''.join(build_order_follow_package(slot, extra=True) for slot in range(ORDER_EXTRA_SLOTS))
    extra_order_packages += b''.join(build_order_sit_package(slot, extra=True) for slot in range(ORDER_EXTRA_SLOTS))
    extra_order_packages += b''.join(build_order_follow_package(slot, pace, extra=True) for pace in range(len(ORDER_PACES)) for slot in range(ORDER_EXTRA_SLOTS))
    extra_order_packages += b''.join(build_order_follow_actor_package(slot, extra=True) for slot in range(ORDER_EXTRA_SLOTS))
    markers = b''
    for slot in range(WAIT_SLOTS):
        quest += sub('ALST', struct.pack('<I', slot)) + sub('ALID', f'WaitNPC{slot}\0'.encode())
        # Optional, allow reuse/reserved, actors only. No essential/protected/quest-object flags.
        # No fill-type subrecord: intentionally empty, like Fallout4.esm's optional script-filled aliases.
        quest += sub('FNAM', struct.pack('<I', 0x4020A))
        # ALPC is the alias package field (ALSP would assign a spell). Bind this
        # exact original Wait package at the existing quest's priority.
        quest += sub('ALPC', struct.pack('<I', PACKAGE_BASE + slot))
        quest += sub('VTCK', bytes(4)) + sub('ALED')
        packages += build_package(PACKAGE_BASE + slot, MARKER_FIRST + slot)
        data = sub('EDID', f'SYNTH_WaitAnchor{slot}\0'.encode())
        data += sub('NAME', struct.pack('<I', MARKER_BASE)) + sub('DATA', bytes(24))
        markers += record('REFR', MARKER_FIRST + slot, data, 0x400)  # Persistent, owned invisible marker.
    # Preserve the retired restraint receipts for load migration only. New Wait
    # assignments never fill these aliases or change generic restraint.
    for slot in range(WAIT_SLOTS):
        quest += sub('ALST', struct.pack('<I', WAIT_SLOTS + slot))
        quest += sub('ALID', f'RestraintOwned{slot}\0'.encode())
        quest += sub('FNAM', struct.pack('<I', 0x4020A))
        quest += sub('VTCK', bytes(4)) + sub('ALED')
    marker_base = record('STAT', MARKER_BASE, sub('EDID', b'SYNTH_WaitAnchorBase\0') + sub('OBND', bytes(12)))
    cell = record('CELL', MARKER_CELL, sub('EDID', b'SYNTH_InternalWaitAnchors\0') + sub('DATA', b'\x01\x00'))
    cell += group(MARKER_CELL, 6, group(MARKER_CELL, 8, markers))
    cells = group(b'CELL', 0, group(0, 2, group(5, 3, cell)))
    return record('TES4', 0, header) + group(b'STAT', 0, marker_base) + group(b'BOOK', 0, build_diary_book_template()) + \
        group(b'NPC_', 0, creator_records()) + \
        group(b'PACK', 0, packages + activities + order_packages + extra_order_packages) + \
        group(b'QUST', 0, record('QUST', WAIT_QUEST, quest) + build_approach_quest() + build_approach_quest(visit=True) +
                       schedule + build_order_quest() + build_order_quest(extra=True)) + cells


def plugin_records(data):
    """FormID -> (tag, bytes) for every record; groups are walked, not kept."""
    records, offset = {}, 0
    while offset < len(data):
        tag, size, _, form = struct.unpack_from('<4sIII', data, offset)
        if tag == b'GRUP':
            offset += 24
            continue
        if form in records:
            raise ValueError(f'duplicate FormID {form:08X}')
        records[form] = (tag.decode(), data[offset:offset + 24 + size])
        offset += 24 + size
    return records


def verify_plugin(data):
    """Byte-exact allowlist includes signed Wait priority100, inputs and record ownership."""
    if data != build_plugin():
        raise ValueError('SYNTH.esp is not the original deterministic wait package')
    records = plugin_records(data)
    # Companion orders slots 0..3 keep their exact original FormIDs.
    orders = {form: tag for form, (tag, _) in records.items() if ORDER_QUEST <= form < CREATOR_FIRST}
    expected = {ORDER_QUEST: 'QUST'} | {ORDER_FOLLOW_FIRST + slot: 'PACK' for slot in range(ORDER_SLOTS)} |         {ORDER_SIT_FIRST + slot: 'PACK' for slot in range(ORDER_SLOTS)} |         {ORDER_PACE_FIRST + index: 'PACK' for index in range(len(ORDER_PACES) * ORDER_SLOTS)} |         {ORDER_FOLLOW_ACTOR_FIRST + slot: 'PACK' for slot in range(ORDER_SLOTS)}
    if orders != expected:
        raise ValueError('SYNTH.esp companion order records are not the owned set')
    # Create Character owns exactly three NPC_ bases per catalog face from CREATOR_FIRST.
    creators = {form: tag for form, (tag, _) in records.items() if CREATOR_FIRST <= form < ORDER_EXTRA_QUEST}
    if creators != {CREATOR_FIRST + i: 'NPC_' for i in range(3 * len(creator_faces()))}:
        raise ValueError('SYNTH.esp Create Character bases are not the owned set')
    # Additive order slots 4..19 and physical diary BOOK template.
    extra_orders = {form: tag for form, (tag, _) in records.items() if ORDER_EXTRA_QUEST <= form < DIARY_BOOK_TEMPLATE}
    expected_extra = {ORDER_EXTRA_QUEST: 'QUST'} | {ORDER_EXTRA_FOLLOW_FIRST + slot: 'PACK' for slot in range(ORDER_EXTRA_SLOTS)} |         {ORDER_EXTRA_SIT_FIRST + slot: 'PACK' for slot in range(ORDER_EXTRA_SLOTS)} |         {ORDER_EXTRA_PACE_FIRST + index: 'PACK' for index in range(len(ORDER_PACES) * ORDER_EXTRA_SLOTS)} |         {ORDER_EXTRA_FOLLOW_ACTOR_FIRST + slot: 'PACK' for slot in range(ORDER_EXTRA_SLOTS)}
    if extra_orders != expected_extra:
        raise ValueError('SYNTH.esp additive companion order records are not the owned set')
    diaries = {form: tag for form, (tag, _) in records.items() if form >= DIARY_BOOK_TEMPLATE}
    if diaries != {DIARY_BOOK_TEMPLATE: 'BOOK'}:
        raise ValueError('SYNTH.esp physical diary template record is not the owned set')


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', type=Path, required=True)
    args = parser.parse_args()
    args.output.parent.mkdir(parents=True, exist_ok=True)
    args.output.write_bytes(build_plugin())
    verify_plugin(args.output.read_bytes())
    print('Authored and verified: ' + str(args.output))
