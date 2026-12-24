#!/usr/bin/env python3
"""
How much of a service recording's sound is held notes, every 0.1 s.

The 5 s music/speech windows say that a song's music has begun or stopped; this says when, inside
the window. A held note is a narrow peak in the spectrum that stays put for 0.4 s: instruments and
singing are full of them, while speech glides and room noise has none. The level of the recording
does not matter, so a noisy room reads the same as a quiet one.

Usage:
    python3 measure_sustained_notes.py <audio_path>

Output (stdout):
    JSON: {"frame_seconds", "audio_seconds", "notes": [percent of the sound, 0-100, per frame]}

Errors are written to stderr with a non-zero exit code; nothing is written to stdout unless the
whole file was measured.
"""

import json
import subprocess
import sys

import numpy as np

SAMPLE_RATE = 8000
FFT = 2048
HOP = 800
# 150-2500 Hz: the range of voices, piano and organ that survives a church recording.
LOW_BIN, HIGH_BIN = 38, 640
# A peak stands this far above its neighbourhood, measured over 25 bins (about 100 Hz).
PEAK_RATIO, NEIGHBOURHOOD = 2.0, 25
# Frames either side of a peak that must hold it too.
HOLD_FRAMES = 2
CHUNK_FRAMES = 3000


def notes_of(samples: np.ndarray) -> np.ndarray:
    """The share of each frame's sound in held peaks; the first and last HOLD_FRAMES are context."""
    frames = np.lib.stride_tricks.sliding_window_view(samples, FFT)[::HOP]
    spectrum = np.abs(np.fft.rfft(frames * np.hanning(FFT), axis=1))[:, LOW_BIN:HIGH_BIN]
    half = NEIGHBOURHOOD // 2
    totals = np.cumsum(np.pad(spectrum, ((0, 0), (half + 1, half)), mode="edge"), axis=1)
    around = (totals[:, NEIGHBOURHOOD:] - totals[:, :-NEIGHBOURHOOD]) / NEIGHBOURHOOD
    around = np.pad(around, ((0, 0), (0, spectrum.shape[1] - around.shape[1])), mode="edge")
    peaks = np.where(spectrum > PEAK_RATIO * around, spectrum, 0)
    context = np.pad(spectrum, ((HOLD_FRAMES, HOLD_FRAMES), (0, 0)), mode="edge")
    held = np.minimum(np.minimum(context[2 * HOLD_FRAMES:], context[: -2 * HOLD_FRAMES]), peaks)

    return 100 * held.sum(axis=1) / (spectrum.sum(axis=1) + 1e-6)


def main() -> int:
    if len(sys.argv) != 2:
        print("Usage: measure_sustained_notes.py <audio_path>", file=sys.stderr)
        return 2

    decoded = subprocess.run(
        ["ffmpeg", "-nostdin", "-v", "error", "-i", sys.argv[1], "-vn", "-ar", str(SAMPLE_RATE), "-ac", "1", "-f", "f32le", "-"],
        capture_output=True,
    )
    if decoded.returncode != 0 or not decoded.stdout:
        print(f"Could not decode the audio: {decoded.stderr.decode(errors='replace').strip()}", file=sys.stderr)
        return 1

    audio = np.frombuffer(decoded.stdout, dtype="<f4")
    count = len(audio) // HOP + 1
    padded = np.pad(audio, (FFT // 2, FFT))
    notes = []
    for first in range(0, count, CHUNK_FRAMES):
        last = min(count, first + CHUNK_FRAMES)
        lead = min(first, HOLD_FRAMES)
        tail = min(count - last, HOLD_FRAMES)
        measured = notes_of(padded[(first - lead) * HOP : (last + tail - 1) * HOP + FFT])
        notes.extend(measured[lead : lead + last - first].tolist())

    print(json.dumps({
        "frame_seconds": HOP / SAMPLE_RATE,
        "audio_seconds": round(len(audio) / SAMPLE_RATE, 3),
        "notes": [round(value, 1) for value in notes],
    }))

    return 0


if __name__ == "__main__":
    sys.exit(main())
