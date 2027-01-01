#!/usr/bin/env python3
"""
مولّد التعليق الصوتي العربي العصبي (Microsoft Edge Neural TTS) بدون الحاجة لأي مفتاح API.
يثبّت حزمة edge-tts تلقائياً عند أول تشغيل إن لم تكن مثبّتة.
"""
import asyncio
import json
import subprocess
import sys
import time


def ensure_edge_tts():
    try:
        import edge_tts  # noqa: F401
    except ImportError:
        import importlib
        import site

        print("[TTS] Installing edge-tts for Arabic Neural Voiceover...", flush=True)
        subprocess.check_call([sys.executable, "-m", "pip", "install", "--quiet", "edge-tts"])
        site.addsitedir(site.getusersitepackages())
        importlib.invalidate_caches()


async def synthesize(text: str, voice: str, rate: str, out_path: str):
    import edge_tts

    communicate = edge_tts.Communicate(text=text, voice=voice, rate=rate)
    sentences = []
    with open(out_path, "wb") as audio:
        async for chunk in communicate.stream():
            if chunk["type"] == "audio":
                audio.write(chunk["data"])
            elif chunk["type"] == "SentenceBoundary":
                start = chunk["offset"] / 10_000
                sentences.append({"startMs": start, "endMs": start + chunk["duration"] / 10_000, "text": chunk["text"]})
    # توقيت الجمل يُستعمل لملف الترجمة SRT
    if sentences:
        with open(out_path + ".json", "w", encoding="utf-8") as meta:
            json.dump(sentences, meta, ensure_ascii=False)


def main():
    if len(sys.argv) < 5:
        print("Usage: python tts-helper.py <voice> <rate> <output_mp3> <text>", file=sys.stderr)
        sys.exit(1)

    voice = sys.argv[1]
    rate = sys.argv[2]
    out_path = sys.argv[3]
    text = sys.argv[4]

    ensure_edge_tts()
    # خدمة الصوت تقطع الاتصال أحيانًا: نعيد المحاولة بعد انتظار قصير
    attempts = 3
    for attempt in range(1, attempts + 1):
        try:
            asyncio.run(synthesize(text, voice, rate, out_path))
            return
        except Exception as error:
            if attempt == attempts:
                raise
            print(f"[TTS] {type(error).__name__}, retry {attempt}/{attempts - 1}", flush=True)
            time.sleep(4 * attempt)


if __name__ == "__main__":
    main()
