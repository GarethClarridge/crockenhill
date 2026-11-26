#!/usr/bin/env python3
"""
Speaker embedding extraction using ECAPA-TDNN (speechbrain/spkrec-ecapa-voxceleb).

The window policy is the one measured in docs/plans/SPEAKER-IDENTIFICATION-ROOT-CAUSE-2026-09-03.md
§10-11 (7.1% EER, 95.2% rank-1 on 104 sermons; 9.1% EER over 944 labelled recordings): five
60-second windows centred at 15/32/50/68/85% of the recording, each embedding L2-normalised,
averaged, then normalised again. A window with under 15 seconds of audio is dropped.

The September measurement skipped recordings under 300 seconds. Here the same five centres are
clamped inside the recording instead, so a short talk still gets up to five (overlapping) windows
and a talk under 60 seconds is one window of the whole clip. For recordings of 200 seconds or more
the windows are identical to the measured ones. Short-talk accuracy is measured separately before
it is relied on.

Usage:
    python3 extract_ecapa_embedding.py extract <audio_path> --model-dir DIR

Output (stdout), on success:
    {"embedding": [192 floats], "duration_used": s, "window_count": n,
     "audio_duration": s, "policy": "..."}

Exit codes: 0 success; 1 failure (message on stderr); 3 insufficient audio (no window reached
15 seconds), reported on stderr as "insufficient_audio: ...".
"""

import argparse
import json
import os
import subprocess
import sys
import tempfile
import warnings

POLICY = "ecapa-5x60-centred-v1"
SAMPLE_RATE = 16000
WINDOW_SECONDS = 60.0
MIN_WINDOW_SECONDS = 15.0
CENTRES = (0.15, 0.32, 0.50, 0.68, 0.85)
EXIT_INSUFFICIENT_AUDIO = 3
# A stretch counts as silence when every sample stays under -50 dB for a second or more, so the
# pauses inside speech are not counted. The same test as ffmpeg's silencedetect=noise=-50dB:d=1.
SILENCE_AMPLITUDE = 10 ** (-50 / 20)
SILENCE_MIN_SECONDS = 1.0


def probe_duration(path: str) -> float:
    result = subprocess.run(
        ["ffprobe", "-v", "error", "-show_entries", "format=duration", "-of", "csv=p=0", path],
        capture_output=True,
        text=True,
    )
    try:
        return float(result.stdout.strip())
    except ValueError:
        return 0.0


def window_starts(duration: float) -> list:
    """Start offsets for each window, deduplicated, in order."""
    if duration <= WINDOW_SECONDS:
        return [0.0]

    latest_start = duration - WINDOW_SECONDS
    starts = []
    for centre in CENTRES:
        start = min(max(0.0, centre * duration - WINDOW_SECONDS / 2), latest_start)
        start = round(start, 3)
        if start not in starts:
            starts.append(start)

    return starts


def quiet_samples(samples) -> int:
    """How many samples sit in silences of at least SILENCE_MIN_SECONDS."""
    import numpy as np

    quiet = np.concatenate(([False], np.abs(samples) < SILENCE_AMPLITUDE, [False]))
    edges = np.flatnonzero(quiet[1:] != quiet[:-1])
    runs = edges[1::2] - edges[::2]

    return int(runs[runs >= SAMPLE_RATE * SILENCE_MIN_SECONDS].sum())


def decode_window(path: str, start: float):
    import soundfile as sf

    with tempfile.NamedTemporaryFile(suffix=".wav", delete=False) as handle:
        temp_path = handle.name

    try:
        result = subprocess.run(
            ["ffmpeg", "-v", "error", "-ss", str(start), "-t", str(WINDOW_SECONDS), "-i", path,
             "-ac", "1", "-ar", str(SAMPLE_RATE), "-y", temp_path],
            capture_output=True,
        )
        if result.returncode != 0:
            return None
        samples, _ = sf.read(temp_path, dtype="float32")
        return samples
    finally:
        try:
            os.unlink(temp_path)
        except OSError:
            pass


def extract(audio_path: str, model_dir: str) -> None:
    warnings.filterwarnings("ignore")

    try:
        import numpy as np
        import torch
        from speechbrain.inference.speaker import EncoderClassifier
    except ImportError as error:
        print(f"Missing dependency: {error}", file=sys.stderr)
        sys.exit(1)

    if not os.path.exists(audio_path):
        print(f"Audio file not found: {audio_path}", file=sys.stderr)
        sys.exit(1)

    if not os.path.isfile(os.path.join(model_dir, "embedding_model.ckpt")):
        print(f"ECAPA model not found in {model_dir}", file=sys.stderr)
        sys.exit(1)

    duration = probe_duration(audio_path)
    if duration <= 0:
        print(f"Could not read the duration of {audio_path}", file=sys.stderr)
        sys.exit(1)

    try:
        encoder = EncoderClassifier.from_hparams(
            source=model_dir,
            savedir=model_dir,
            overrides={"pretrained_path": model_dir},
            run_opts={"device": "cpu"},
        )
    except Exception as error:
        print(f"Failed to load the ECAPA model: {error}", file=sys.stderr)
        sys.exit(1)

    embeddings = []
    seconds_used = 0.0
    samples_used = 0
    samples_quiet = 0
    for start in window_starts(duration):
        samples = decode_window(audio_path, start)
        if samples is None or len(samples) < SAMPLE_RATE * MIN_WINDOW_SECONDS:
            continue
        try:
            with torch.no_grad():
                vector = encoder.encode_batch(torch.from_numpy(samples).unsqueeze(0)).squeeze().numpy()
        except Exception as error:
            print(f"Failed to extract embedding: {error}", file=sys.stderr)
            sys.exit(1)
        norm = np.linalg.norm(vector)
        if norm == 0:
            continue
        embeddings.append(vector / norm)
        seconds_used += len(samples) / SAMPLE_RATE
        samples_used += len(samples)
        samples_quiet += quiet_samples(samples)

    if not embeddings:
        print(
            f"insufficient_audio: no window of {audio_path} ({duration:.1f}s) reached {MIN_WINDOW_SECONDS:.0f}s",
            file=sys.stderr,
        )
        sys.exit(EXIT_INSUFFICIENT_AUDIO)

    mean = np.mean(embeddings, axis=0)
    mean = mean / np.linalg.norm(mean)

    print(json.dumps({
        "embedding": [float(value) for value in mean],
        "duration_used": round(seconds_used, 2),
        "window_count": len(embeddings),
        "audible_share": round(1 - samples_quiet / samples_used, 4),
        "audio_duration": round(duration, 2),
        "policy": POLICY,
    }))


def main() -> None:
    parser = argparse.ArgumentParser(description="ECAPA-TDNN speaker embedding extraction")
    subparsers = parser.add_subparsers(dest="command", required=True)

    extract_parser = subparsers.add_parser("extract", help="Extract a speaker embedding")
    extract_parser.add_argument("audio_path", help="Path to the audio file")
    extract_parser.add_argument("--model-dir", required=True, help="Directory holding the baked ECAPA model")

    args = parser.parse_args()

    if args.command == "extract":
        extract(args.audio_path, args.model_dir)


if __name__ == "__main__":
    main()
