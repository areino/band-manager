#!/usr/bin/env python3
"""bm_analyze.py: analyse an audio or video file locally (key, tempo, chord chart)
and push the result to Band Manager's api.php. No LLM, no cloud audio service.

Requirements:  ffmpeg on the PATH,  pip install librosa numpy scipy

Examples:
  bm_analyze.py song.mp3 --band "Blue Roses" --title "Jolene" --artist "Dolly Parton"
  bm_analyze.py take.mp4 --band "Blue Roses" --title "Jolene" --dry-run
  bm_analyze.py --list-bands

Connection settings (first one found wins): --url/--token flags, BM_URL/BM_TOKEN
environment variables, or ~/.config/bandmanager.json  {"url": "...api.php", "token": "..."}
"""
import argparse, itertools, json, os, shutil, subprocess, sys, tempfile
import urllib.error, urllib.request

SR = 22050
HOP = 512

NOTE_SHARP = ['C', 'C#', 'D', 'D#', 'E', 'F', 'F#', 'G', 'G#', 'A', 'A#', 'B']
NOTE_FLAT = ['C', 'Db', 'D', 'Eb', 'E', 'F', 'Gb', 'G', 'Ab', 'A', 'Bb', 'B']
KEY_MAJOR = ['C', 'Db', 'D', 'Eb', 'E', 'F', 'F#', 'G', 'Ab', 'A', 'Bb', 'B']
KEY_MINOR = ['Cm', 'C#m', 'Dm', 'Ebm', 'Em', 'Fm', 'F#m', 'Gm', 'G#m', 'Am', 'Bbm', 'Bm']
FLAT_KEYS = {'F', 'Bb', 'Eb', 'Ab', 'Db', 'Gb', 'Dm', 'Gm', 'Cm', 'Fm', 'Bbm', 'Ebm'}
# Krumhansl-Kessler key profiles
PROFILE_MAJOR = [6.35, 2.23, 3.48, 2.33, 4.38, 4.09, 2.52, 5.19, 2.39, 3.66, 2.29, 2.88]
PROFILE_MINOR = [6.33, 2.68, 3.52, 5.38, 2.60, 3.53, 2.54, 4.75, 3.98, 2.69, 3.34, 3.17]


def die(msg):
    sys.exit('error: ' + msg)


# ---------------------------------------------------------------- audio

def decode(path, start, end):
    """Any audio/video file -> mono 22.05 kHz wav, via ffmpeg."""
    ffmpeg = os.environ.get('FFMPEG', 'ffmpeg')
    if not shutil.which(ffmpeg):
        die('ffmpeg not found. Install it (e.g. "brew install ffmpeg" / "apt install ffmpeg") or set FFMPEG=/path/to/ffmpeg')
    fd, wav = tempfile.mkstemp(suffix='.wav')
    os.close(fd)
    cmd = [ffmpeg, '-v', 'error', '-y']
    if start:
        cmd += ['-ss', str(start)]
    cmd += ['-i', path]
    if end:
        cmd += ['-t', str(end - (start or 0))]
    cmd += ['-vn', '-ac', '1', '-ar', str(SR), '-f', 'wav', wav]
    r = subprocess.run(cmd, capture_output=True, text=True)
    if r.returncode != 0:
        os.unlink(wav)
        die('ffmpeg could not read the file: ' + r.stderr.strip()[:300])
    return wav


def detect_key(chroma):
    """Krumhansl-Schmuckler on the average chroma. Returns (name, margin)."""
    import numpy as np
    v = chroma.mean(axis=1)
    scores = []
    for mode, prof in (('major', PROFILE_MAJOR), ('minor', PROFILE_MINOR)):
        for tonic in range(12):
            scores.append((np.corrcoef(np.roll(prof, tonic), v)[0, 1], mode, tonic))
    scores.sort(reverse=True)
    best, second = scores[0], scores[1]
    name = KEY_MAJOR[best[2]] if best[1] == 'major' else KEY_MINOR[best[2]]
    alt = KEY_MAJOR[second[2]] if second[1] == 'major' else KEY_MINOR[second[2]]
    return name, float(best[0] - second[0]), alt


def chord_templates(sevenths):
    import numpy as np
    quals = [('', [0, 4, 7], 1.0), ('m', [0, 3, 7], 1.0)]
    if sevenths:
        quals += [('7', [0, 4, 7, 10], 0.97), ('m7', [0, 3, 7, 10], 0.97)]
    tpl, meta = [], []
    for root in range(12):
        for suffix, ivs, prior in quals:
            v = np.zeros(12)
            for iv in ivs:
                v[(root + iv) % 12] = 1.0
            v[root] *= 1.2                       # root a little stronger
            tpl.append(v / np.linalg.norm(v))
            meta.append((root, suffix, prior))
    return np.array(tpl), meta


def analyse(path, a):
    import numpy as np
    import librosa

    wav = decode(path, a.start, a.end)
    try:
        y, sr = librosa.load(wav, sr=SR, mono=True)
    finally:
        os.unlink(wav)
    if len(y) < sr * 5:
        die('audio shorter than 5 seconds, nothing reliable to analyse')

    y_h, y_p = librosa.effects.hpss(y)
    tuning = float(librosa.estimate_tuning(y=y_h, sr=sr))

    # tempo and beat grid (from the percussive part)
    onset = librosa.onset.onset_strength(y=y_p, sr=sr, hop_length=HOP)
    kw = {'bpm': a.bpm} if a.bpm else {}
    tempo, beats = librosa.beat.beat_track(onset_envelope=onset, sr=sr, hop_length=HOP, **kw)
    tempo = float(np.atleast_1d(tempo)[0])
    if len(beats) < 8:
        die('could not find a steady beat (try --bpm)')

    # key and chords (from the harmonic part)
    chroma = librosa.feature.chroma_cqt(y=y_h, sr=sr, hop_length=HOP, tuning=tuning)
    key, margin, alt = detect_key(chroma)
    key = a.key or key

    result = {'key': key, 'key_margin': round(margin, 3), 'key_alternative': alt,
              'bpm': int(round(tempo)), 'bpm_raw': round(tempo, 1), 'beats': int(len(beats)),
              'duration_s': round(len(y) / sr, 1), 'chords': ''}
    if a.no_chords:
        return result

    # extend the beat grid back to the start so the intro is not lost
    step = float(np.median(np.diff(beats)))
    n_pre = int(beats[0] // step)
    if n_pre:
        beats = np.concatenate([np.round(beats[0] - step * np.arange(n_pre, 0, -1)).astype(int), beats])

    # one chroma vector per beat
    edges = np.append(beats, chroma.shape[1])
    bchroma = librosa.util.sync(chroma, edges, aggregate=np.median, pad=False)   # (12, n_beats)
    bchroma = bchroma / (np.linalg.norm(bchroma, axis=0, keepdims=True) + 1e-9)

    tpl, meta = chord_templates(a.sevenths)
    sim = tpl @ bchroma                                                          # (n_chords, n_beats)
    sim = sim * np.array([m[2] for m in meta])[:, None]
    prob = np.exp(8.0 * (sim - sim.max(axis=0)))
    prob /= prob.sum(axis=0)
    trans = librosa.sequence.transition_loop(len(meta), 0.85)                    # chords rarely change on every beat
    path_ids = librosa.sequence.viterbi(prob, trans)

    names = NOTE_FLAT if key in FLAT_KEYS else NOTE_SHARP
    labels = [names[meta[i][0]] + meta[i][1] for i in path_ids]
    result['chords'] = build_chart(labels, key, int(round(tempo)), a)
    return result


# ---------------------------------------------------------------- chord chart

def best_offset(labels, bpb):
    """Beat tracking does not know where bar 1 starts. Pick the shift that puts the most
    chord changes exactly on a bar line (ties go to the smallest shift)."""
    best, best_n = 0, -1
    for o in range(bpb):
        n = sum(1 for i in range(o + bpb, len(labels), bpb) if labels[i] != labels[i - 1])
        if n > best_n:
            best, best_n = o, n
    return best


def build_chart(labels, key, bpm, a):
    """beat-level chord labels -> bars -> text chart."""
    bpb = a.beats_per_bar
    off = a.offset_beats if a.offset_beats is not None else best_offset(labels, bpb)
    if off:                                     # keep the partial first bar instead of dropping it
        labels = [labels[0]] * (bpb - off) + labels
    bars = []
    for i in range(0, len(labels) - bpb + 1, bpb):          # whole bars only
        beats = labels[i:i + bpb]
        runs = [(k, len(list(g))) for k, g in itertools.groupby(beats)]
        keep = [k for k, n in runs if n >= a.min_run] or [max(runs, key=lambda r: r[1])[0]]
        merged = [k for k, _ in itertools.groupby(keep)]
        bars.append(' '.join(merged))

    lines = []
    for i in range(0, len(bars), a.bars_per_line):
        lines.append('| ' + ' | '.join(bars[i:i + a.bars_per_line]) + ' |')
    out, total = [], 0
    for line, g in itertools.groupby(lines):                 # collapse repeated lines: "... x4"
        n = len(list(g))
        out.append(line + (f' x{n}' if n > 1 else ''))
        total += n
    head = f'Key: {key}   BPM: {bpm}   ({bpb}/4, {a.bars_per_line} bars per line)'
    return head + '\n\n' + '\n'.join(out)


# ---------------------------------------------------------------- Band Manager API

def load_conn(a):
    cfg = {}
    p = os.path.expanduser('~/.config/bandmanager.json')
    if os.path.isfile(p):
        cfg = json.load(open(p))
    url = a.url or os.environ.get('BM_URL') or cfg.get('url')
    token = a.token or os.environ.get('BM_TOKEN') or cfg.get('token')
    if not url or not token:
        die('missing API settings: use --url/--token, BM_URL/BM_TOKEN, or ~/.config/bandmanager.json')
    return url, token


def call(url, token, payload=None):
    headers = {'Authorization': 'Bearer ' + token, 'User-Agent': 'bm-analyze/1.0'}
    data = None
    if payload is not None:
        data = json.dumps(payload).encode()
        headers['Content-Type'] = 'application/json'
    req = urllib.request.Request(url, data=data, headers=headers, method='POST' if data else 'GET')
    try:
        with urllib.request.urlopen(req, timeout=30) as r:
            return json.load(r)
    except urllib.error.HTTPError as e:
        body = e.read().decode(errors='replace')
        try:
            body = json.loads(body).get('error', body)
        except Exception:
            pass
        die(f'API said {e.code}: {body}')
    except urllib.error.URLError as e:
        die(f'could not reach the API: {e.reason}')


# ---------------------------------------------------------------- main

def main():
    ap = argparse.ArgumentParser(description='Analyse a recording locally and push key/tempo/chords to Band Manager.')
    ap.add_argument('file', nargs='?', help='audio or video file')
    ap.add_argument('--band', help='band name or id')
    ap.add_argument('--title', help='song title (default: file name)')
    ap.add_argument('--artist', help='artist, stored in the song notes')
    ap.add_argument('--overwrite', action='store_true', help='replace values that already exist in Band Manager')
    ap.add_argument('--dry-run', action='store_true', help='analyse and print, do not push')
    ap.add_argument('--list-bands', action='store_true', help='list the bands known to the API and exit')
    g = ap.add_argument_group('analysis')
    g.add_argument('--bpm', type=float, help='force a tempo (fixes half/double-time mistakes)')
    g.add_argument('--key', help='force the key instead of detecting it, e.g. Am')
    g.add_argument('--sevenths', action='store_true', help='also detect dominant 7th and minor 7th chords')
    g.add_argument('--no-chords', action='store_true', help='only key and tempo')
    g.add_argument('--beats-per-bar', type=int, default=4)
    g.add_argument('--offset-beats', type=int, default=None, help='skip N beats before the first bar (default: auto-align bar lines to chord changes)')
    g.add_argument('--bars-per-line', type=int, default=4)
    g.add_argument('--min-run', type=int, default=2, help='a chord must last this many beats inside a bar to be shown')
    g.add_argument('--start', type=float, help='analyse from this second')
    g.add_argument('--end', type=float, help='analyse until this second')
    c = ap.add_argument_group('connection')
    c.add_argument('--url', help='full URL of api.php')
    c.add_argument('--token')
    a = ap.parse_args()

    if a.list_bands:
        url, token = load_conn(a)
        for b in call(url + ('&' if '?' in url else '?') + 'action=bands', token)['bands']:
            print(f"{b['id']}  {b['name']}  ({b['songs']} songs)")
        return
    if not a.file:
        ap.error('give a file to analyse (or use --list-bands)')
    if not os.path.isfile(a.file):
        die('file not found: ' + a.file)

    title = a.title or os.path.splitext(os.path.basename(a.file))[0]
    print(f'Analysing "{a.file}" ...', file=sys.stderr)
    r = analyse(a.file, a)

    print(f'\nSong:   {title}' + (f' - {a.artist}' if a.artist else ''))
    note = '' if r['key_margin'] > 0.05 else f"  (close call with {r['key_alternative']}, check by ear or use --key)"
    print(f"Key:    {r['key']}{note}")
    print(f"Tempo:  {r['bpm']} BPM  (raw {r['bpm_raw']}; if it sounds half or double speed, use --bpm)")
    if r['chords']:
        print('\n' + r['chords'])

    if a.dry_run:
        print('\n(dry run, nothing sent)')
        return

    url, token = load_conn(a)
    payload = {'action': 'song', 'title': title, 'key': r['key'], 'bpm': r['bpm'],
               'chords': r['chords'], 'overwrite': a.overwrite}
    if a.band:
        payload['band'] = a.band
    if a.artist:
        payload['artist'] = a.artist
    res = call(url, token, payload)
    s = res['song']
    print(f"\nBand Manager: {res['result']} \"{s['title']}\" in {s['band']}"
          + (f", set: {', '.join(res['changed'])}" if res['changed'] else ''))
    if res['kept_existing']:
        print(f"  kept existing {', '.join(res['kept_existing'])} (use --overwrite to replace)")


if __name__ == '__main__':
    main()
