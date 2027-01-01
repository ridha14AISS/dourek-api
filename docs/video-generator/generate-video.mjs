/**
 * مولّد الفيديو التعليمي الآلي لمنصة «دورك» (Dourek AI Video Generator)
 * ----------------------------------------------------------------------
 * يقوم هذا السكريبت بـ:
 * 1. توليد التعليق الصوتي العربي بالذكاء الاصطناعي لكل مشهد (Edge Neural Arabic TTS مجاناً، أو ElevenLabs / OpenAI).
 * 2. قياس المدة الزمنية الدقيقة لكل مقطع صوتي لضمان تزامن 100% بين الصورة والصوت.
 * 3. تشغيل وضع العرض الآمن (dourek_demo) تلقائياً عند الحاجة دون المساس بقاعدة البيانات الأساسية.
 * 4. فتح واجهة «دورك» الحقيقية عبر Playwright بدقة Full HD (1920x1080) وتنفيذ خطوات المواطن كاملةً:
 *    - استعراض الرئيسية والانتقال للتسجيل
 *    - إنشاء حساب جديد برقم الهاتف وتاريخ الميلاد والولاية والبلدية
 *    - تأكيد نافذة قفل تاريخ الميلاد
 *    - حجز موعد استخراج وثيقة عبر الخطوات الأربع (مع إبراز أولوية تلاميذ BEM والوثائق المطلوبة)
 *    - استخراج وصل الموعد وتكبير رمز الـ QR أمام الكاميرا
 *    - استعراض إدارة الموعد (التأجيل/الإلغاء) وإشعارات الهاتف
 *    - عرض خطوة حجز موعد استلام وثيقة جاهزة وشاشة الخاتمة الرسمية
 * 5. دمج مسارات الصوت والفيديو وتصدير ملف MP4 جاهز للنشر + ملف ترجمة عربية SRT.
 */

import { spawn, spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import fs from 'node:fs';
import net from 'node:net';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import ffmpegPath from 'ffmpeg-static';
import { chromium } from 'playwright';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);

const API_DIR = path.resolve(__dirname, '..', '..');
const WEB_DIR = path.resolve(API_DIR, '..', 'dourek-web');
const args = new Set(process.argv.slice(2));
// لغة التعليق الصوتي: العربية افتراضيًا، أو الإنجليزية مع --en (شريط الشرح على الشاشة يبقى عربيًا)
const VOICE_LANG = args.has('--en') ? 'en' : 'ar';

const OUTPUT_DIR = path.join(__dirname, 'output');
const TEMP_DIR = path.join(OUTPUT_DIR, '.tmp');
const AUDIO_DIR = path.join(TEMP_DIR, `audio-${VOICE_LANG}`);
const RAW_VIDEO = path.join(TEMP_DIR, 'raw-video.mkv');
const FPS = 30;

const WEB_URL = process.env.DOUREK_WEB_URL || 'http://127.0.0.1:5173';
const API_URL = process.env.DOUREK_API_URL || 'http://127.0.0.1:8000/api';

// إعدادات محرك الصوت الذكي: edge (افتراضي مجاني بصوت جزائري عصبي) | elevenlabs | openai
const TTS_PROVIDER = (process.env.TTS_PROVIDER || 'edge').toLowerCase();
// أصوات مقترحة لـ Edge Neural: ar-DZ-IsmaelNeural (رجالي جزائري) | ar-DZ-AminaNeural (نسائي جزائري) | ar-SA-HamedNeural
const EDGE_VOICE = process.env.EDGE_VOICE || (VOICE_LANG === 'en' ? 'en-US-AndrewMultilingualNeural' : 'ar-DZ-IsmaelNeural');
const EDGE_RATE = process.env.EDGE_RATE || '-3%';

const TTS_ONLY = args.has('--tts-only');
const REGEN_TTS = args.has('--regen-tts');
const AUTO_SERVE = args.has('--auto-serve');
const BURN_SUBTITLES = process.env.BURN_SUBTITLES !== '0';

const scenes = JSON.parse(fs.readFileSync(path.join(__dirname, 'scenes.json'), 'utf8')).map((scene) => ({
    ...scene,
    // كتابة «Doorek» تجعل المعلّق الإنجليزي ينطق الاسم صحيحًا، وتعود «Dourek» في الترجمة
    voiceover: VOICE_LANG === 'en' ? scene.voiceoverEn.replaceAll('Dourek', 'Doorek') : scene.voiceover,
}));

/* ======================== أدوات مساعدة ======================== */

function ensureDirs() {
    for (const dir of [OUTPUT_DIR, TEMP_DIR, AUDIO_DIR]) {
        fs.mkdirSync(dir, { recursive: true });
    }
}

function sleep(ms) {
    return new Promise((resolve) => setTimeout(resolve, ms));
}

function checkPort(port, host = '127.0.0.1') {
    return new Promise((resolve) => {
        const socket = new net.Socket();
        socket.setTimeout(1200);
        socket.once('connect', () => {
            socket.destroy();
            resolve(true);
        });
        socket.once('timeout', () => {
            socket.destroy();
            resolve(false);
        });
        socket.once('error', () => {
            socket.destroy();
            resolve(false);
        });
        socket.connect(port, host);
    });
}

async function waitForHttp(url, timeoutMs = 45000) {
    const start = Date.now();
    while (Date.now() - start < timeoutMs) {
        try {
            const res = await fetch(url);
            if (res.ok) return true;
        } catch {
            // ننتظر إقلاع الخادم
        }
        await sleep(750);
    }
    return false;
}

/** قراءة مدة ملف الصوت بالمللي ثانية عبر ffmpeg مباشرة دون الحاجة إلى ffprobe */
function getAudioDurationMs(filePath) {
    const res = spawnSync(ffmpegPath, ['-i', filePath], { encoding: 'utf8' });
    const log = `${res.stdout || ''}\n${res.stderr || ''}`;
    const match = log.match(/Duration:\s*(\d{2}):(\d{2}):(\d{2})\.(\d{2})/);
    if (!match) {
        throw new Error(`تعذّر قراءة مدة الملف الصوتي: ${filePath}\n${log}`);
    }
    const hours = Number(match[1]);
    const minutes = Number(match[2]);
    const seconds = Number(match[3]);
    const centis = Number(match[4]);
    return ((hours * 3600 + minutes * 60 + seconds) * 1000) + (centis * 10);
}

function formatSrtTime(ms) {
    const totalMs = Math.max(0, Math.round(ms));
    const hours = String(Math.floor(totalMs / 3600000)).padStart(2, '0');
    const minutes = String(Math.floor((totalMs % 3600000) / 60000)).padStart(2, '0');
    const seconds = String(Math.floor((totalMs % 60000) / 1000)).padStart(2, '0');
    const millis = String(totalMs % 1000).padStart(3, '0');
    return `${hours}:${minutes}:${seconds},${millis}`;
}

/* ======================== 1. توليد التعليق الصوتي بالذكاء الاصطناعي ======================== */

async function generateVoiceoverClip(scene, outMp3) {
    if (TTS_PROVIDER === 'openai') {
        const apiKey = process.env.OPENAI_API_KEY;
        if (!apiKey) throw new Error('متغير OPENAI_API_KEY مطلوب عند اختيار TTS_PROVIDER=openai');

        const res = await fetch('https://api.openai.com/v1/audio/speech', {
            method: 'POST',
            headers: {
                Authorization: `Bearer ${apiKey}`,
                'Content-Type': 'application/json',
            },
            body: JSON.stringify({
                model: process.env.OPENAI_TTS_MODEL || 'gpt-4o-mini-tts',
                voice: process.env.OPENAI_TTS_VOICE || 'onyx',
                instructions: VOICE_LANG === 'en'
                    ? 'Speak in a warm, clear and professional tone, like the narrator of an official public service guide.'
                    : 'تحدث باللغة العربية الفصحى المعاصرة بنبرة دافئة وواضحة ومطمئنة كمرشد رسمي لمنصة حكومية رقمية.',
                input: scene.voiceover,
                response_format: 'mp3',
            }),
        });
        if (!res.ok) throw new Error(`OpenAI TTS Error (${res.status}): ${await res.text()}`);
        fs.writeFileSync(outMp3, Buffer.from(await res.arrayBuffer()));
        return;
    }

    if (TTS_PROVIDER === 'elevenlabs') {
        const apiKey = process.env.ELEVENLABS_API_KEY;
        const voiceId = process.env.ELEVENLABS_VOICE_ID || 'onwK4e9ZLuTAKqWW03F9'; // Daniel Multilingual
        if (!apiKey) throw new Error('متغير ELEVENLABS_API_KEY مطلوب عند اختيار TTS_PROVIDER=elevenlabs');

        const res = await fetch(`https://api.elevenlabs.io/v1/text-to-speech/${voiceId}`, {
            method: 'POST',
            headers: {
                'xi-api-key': apiKey,
                'Content-Type': 'application/json',
                Accept: 'audio/mpeg',
            },
            body: JSON.stringify({
                text: scene.voiceover,
                model_id: 'eleven_multilingual_v2',
                voice_settings: { stability: 0.62, similarity_boost: 0.8 },
            }),
        });
        if (!res.ok) throw new Error(`ElevenLabs TTS Error (${res.status}): ${await res.text()}`);
        fs.writeFileSync(outMp3, Buffer.from(await res.arrayBuffer()));
        return;
    }

    // المحرك الافتراضي: Microsoft Edge Neural Arabic TTS عبر بايثون
    const pyHelper = path.join(__dirname, 'tts-helper.py');
    const pyCmd = process.platform === 'win32' ? 'python' : 'python3';
    const run = spawnSync(pyCmd, [pyHelper, EDGE_VOICE, EDGE_RATE, outMp3, scene.voiceover], {
        encoding: 'utf8',
        stdio: 'inherit',
    });
    if (run.status !== 0) {
        throw new Error(`فشل توليد التعليق الصوتي عبر Edge TTS للمشهد ${scene.id}`);
    }
}

/** حذف الصمت من آخر المقطع حتى لا تتباعد المشاهد */
function trimTail(input, output) {
    const res = spawnSync(ffmpegPath, [
        '-y', '-i', input,
        '-af', 'areverse,silenceremove=start_periods=1:start_threshold=-50dB,areverse',
        '-c:a', 'pcm_s16le', output,
    ], { encoding: 'utf8' });
    if (res.status !== 0) throw new Error(`تعذّر تجهيز المقطع الصوتي:\n${res.stderr}`);
}

async function prepareAllAudio() {
    console.log(`\n🎙️ [1/4] توليد التعليق الصوتي بالذكاء الاصطناعي (اللغة: ${VOICE_LANG}، المحرك: ${TTS_PROVIDER})...`);
    const result = [];

    for (const scene of scenes) {
        const mp3Path = path.join(AUDIO_DIR, `${scene.id}.mp3`);
        const wavPath = path.join(AUDIO_DIR, `${scene.id}.wav`);
        const keyPath = path.join(AUDIO_DIR, `${scene.id}.key`);
        // البصمة تعيد التوليد تلقائيًا عند تغيير النص أو الصوت
        const key = createHash('sha1')
            .update([TTS_PROVIDER, EDGE_VOICE, EDGE_RATE, process.env.ELEVENLABS_VOICE_ID, process.env.OPENAI_TTS_VOICE, scene.voiceover].join('|'))
            .digest('hex');
        const cached = !REGEN_TTS && fs.existsSync(wavPath) && fs.existsSync(keyPath)
            && fs.readFileSync(keyPath, 'utf8') === key;

        if (!cached) {
            fs.rmSync(`${mp3Path}.json`, { force: true });
            await generateVoiceoverClip(scene, mp3Path);
            trimTail(mp3Path, wavPath);
            fs.writeFileSync(keyPath, key);
        }
        const durationMs = getAudioDurationMs(wavPath);
        const sentences = fs.existsSync(`${mp3Path}.json`)
            ? JSON.parse(fs.readFileSync(`${mp3Path}.json`, 'utf8'))
            : [{ startMs: 0, endMs: durationMs, text: scene.voiceover }];
        console.log(`   • ${scene.id} (${scene.title}) ${cached ? 'جاهز مسبقًا' : 'تم'} (${(durationMs / 1000).toFixed(1)} ثانية)`);
        result.push({ ...scene, audioPath: wavPath, durationMs, sentences });
    }

    return result;
}

/* ======================== 2. تشغيل خوادم العرض الآمنة تلقائياً ======================== */

/** لا نصوّر أبدًا على خادم غير تجريبي: التصوير ينشئ حسابًا ويحجز مواعيد */
async function assertDemoApi() {
    const info = await fetch(`${API_URL}/up`).then((res) => res.json()).catch(() => null);
    if (info?.demo !== true) {
        throw new Error(`الخادم ${API_URL} ليس في وضع العرض التجريبي. أوقفه ثم أعد المحاولة حتى لا تُكتب بيانات وهمية في القاعدة الحقيقية.`);
    }
}

async function ensureServers() {
    const apiRunning = await checkPort(8000);
    const webRunning = await checkPort(5173);

    if (apiRunning) await assertDemoApi();

    if (apiRunning && webRunning) {
        console.log('\n🌐 الخادمان يعملان بالفعل على المنفذين 8000 و 5173 — سيتم التسجيل مباشرةً.');
        return { stop: async () => {} };
    }

    if (!AUTO_SERVE) {
        throw new Error(
            'واجهة دورك أو خادم API غير مشغّلين حالياً.\n' +
            'شغّل وضع العرض (demo-start.bat) أولاً، أو نفّذ السكريبت مع خيار --auto-serve ليقوم بتشغيلهما تلقائياً.'
        );
    }

    const mysqlRunning = await checkPort(3306);
    if (!mysqlRunning) {
        throw new Error('قاعدة بيانات MySQL غير مشغّلة على المنفذ 3306. افتح Laragon واضغط Start All ثم أعد المحاولة.');
    }

    console.log('\n🚀 تشغيل بيئة العرض التجريبي الآمنة وتحديث تواريخ اليوم (قاعدة dourek_demo المعزولة)...');
    const reset = spawnSync('php', ['artisan', 'demo:reset', '--env=demo', '--yes'], {
        cwd: API_DIR,
        stdio: 'inherit',
    });
    if (reset.status !== 0) throw new Error('فشل تجهيز بيانات العرض التجريبي (demo:reset).');

    const children = [];

    if (!apiRunning) {
        const apiProc = spawn('php', ['-S', '127.0.0.1:8000', '../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'], {
            cwd: path.join(API_DIR, 'public'),
            env: { ...process.env, APP_ENV: 'demo' },
            stdio: 'ignore',
            windowsHide: true,
        });
        children.push(apiProc);
    }

    if (!webRunning) {
        const npmCmd = process.platform === 'win32' ? 'npm.cmd' : 'npm';
        const webProc = spawn(npmCmd, ['run', 'dev', '--', '--host', '127.0.0.1', '--port', '5173', '--strictPort'], {
            cwd: WEB_DIR,
            env: { ...process.env, VITE_API_URL: API_URL },
            stdio: 'ignore',
            windowsHide: true,
            shell: process.platform === 'win32',
        });
        children.push(webProc);
    }

    const apiReady = await waitForHttp(`${API_URL}/up`, 40000);
    const webReady = await waitForHttp(WEB_URL, 40000);

    if (!apiReady || !webReady) {
        for (const proc of children) {
            try { proc.kill(); } catch {}
        }
        throw new Error('انتهت مهلة انتظار إقلاع خادم دورك على المنفذين 8000 و 5173.');
    }

    try {
        await assertDemoApi();
    } catch (err) {
        for (const proc of children) {
            spawnSync('taskkill', ['/PID', String(proc.pid), '/T', '/F'], { stdio: 'ignore' });
        }
        throw err;
    }

    console.log('   ✓ خادم العرض والواجهة جاهزان للتصوير.');

    return {
        stop: async () => {
            for (const proc of children) {
                try {
                    if (process.platform === 'win32' && proc.pid) {
                        spawnSync('taskkill', ['/PID', String(proc.pid), '/T', '/F'], { stdio: 'ignore' });
                    } else {
                        proc.kill('SIGTERM');
                    }
                } catch {}
            }
        },
    };
}

/* ======================== 3. الطبقة البصرية السينمائية (المؤشر + الشريط التوضيحي + الخاتمة) ======================== */

const PRESENTER_INIT_SCRIPT = ({ burnSubtitles }) => {
    try {
        localStorage.setItem('dourek-theme', 'light');
    } catch {}

    // المتصفح الخفي يرفض الإشعارات دائمًا؛ نعرض الحالة التي يراها المواطن أول مرة
    try {
        Object.defineProperty(Notification, 'permission', { get: () => 'default' });
    } catch {}

    window.__dourekPresenterReady = false;

    const mountOverlay = () => {
        if (!document.body || !document.head) {
            requestAnimationFrame(mountOverlay);
            return;
        }
        if (document.getElementById('dourek-ai-overlay-style')) return;

        const style = document.createElement('style');
        style.id = 'dourek-ai-overlay-style';
        style.textContent = `
            /* إخفاء شريط وضع العرض التجريبي أثناء التصوير ليظهر الفيديو بمظهر الإنتاج الرسمي */
            div[role="status"].bg-amber-100 { display: none !important; }

            /* مساحة أسفل الصفحة حتى لا يغطي شريط الشرح الأزرار */
            body { padding-bottom: 110px !important; }

            /* إخفاء شريط التمرير لجمالية الفيديو */
            ::-webkit-scrollbar { width: 0px; height: 0px; }

            #dourek-ai-cursor {
                position: fixed;
                top: -100px;
                left: -100px;
                width: 30px;
                height: 30px;
                pointer-events: none;
                z-index: 2147483646;
                transform-origin: 4px 3px;
                transition: transform 0.14s ease-out;
                filter: drop-shadow(0 3px 6px rgba(0, 0, 0, 0.35));
            }
            #dourek-ai-cursor.clicking { transform: scale(0.82); }
            .dourek-click-ripple {
                position: fixed;
                width: 44px;
                height: 44px;
                margin-left: -22px;
                margin-top: -22px;
                border-radius: 9999px;
                border: 2.5px solid #10B981;
                pointer-events: none;
                z-index: 2147483645;
                animation: dourek-ripple 0.55s ease-out forwards;
            }
            @keyframes dourek-ripple {
                0% { transform: scale(0.4); opacity: 0.95; }
                100% { transform: scale(1.75); opacity: 0; }
            }

            #dourek-ai-caption {
                position: fixed;
                bottom: 26px;
                left: 50%;
                transform: translateX(-50%);
                max-width: min(88vw, 980px);
                width: max-content;
                direction: rtl;
                font-family: 'Cairo', Tahoma, sans-serif;
                background: rgba(15, 29, 23, 0.90);
                backdrop-filter: blur(12px);
                color: #FFFFFF;
                border: 1px solid rgba(16, 185, 129, 0.40);
                border-radius: 18px;
                padding: 12px 24px;
                box-shadow: 0 18px 42px rgba(0, 0, 0, 0.28);
                z-index: 2147483644;
                pointer-events: none;
                transition: opacity 0.35s ease, transform 0.35s ease;
                display: ${burnSubtitles ? 'flex' : 'none'};
                align-items: center;
                gap: 14px;
            }
            #dourek-ai-caption-badge {
                background: linear-gradient(135deg, #10B981, #0F6E4C);
                color: #FFFFFF;
                font-weight: 700;
                font-size: 13px;
                padding: 4px 12px;
                border-radius: 9999px;
                white-space: nowrap;
            }
            #dourek-ai-caption-text {
                font-size: 17px;
                font-weight: 600;
                line-height: 1.5;
            }

            #dourek-ai-outro {
                position: fixed;
                inset: 0;
                background: linear-gradient(135deg, #0D231B 0%, #0F6E4C 100%);
                color: #FFFFFF;
                direction: rtl;
                font-family: 'Cairo', Tahoma, sans-serif;
                display: flex;
                flex-direction: column;
                align-items: center;
                justify-content: center;
                gap: 18px;
                z-index: 2147483647;
                opacity: 0;
                pointer-events: none;
                transition: opacity 0.65s ease;
            }
            #dourek-ai-outro.visible {
                opacity: 1;
            }
        `;
        document.head.appendChild(style);

        const cursor = document.createElement('div');
        cursor.id = 'dourek-ai-cursor';
        cursor.innerHTML = '<svg viewBox="0 0 24 24" width="30" height="30"><path d="M3 2l7 19 2.6-7.6L20 10.6z" fill="#0F6E4C" stroke="#fff" stroke-width="1.6" stroke-linejoin="round"/></svg>';
        document.body.appendChild(cursor);

        const caption = document.createElement('div');
        caption.id = 'dourek-ai-caption';
        caption.innerHTML = `
            <span id="dourek-ai-caption-badge">دورك</span>
            <span id="dourek-ai-caption-text"></span>
        `;
        document.body.appendChild(caption);

        const outro = document.createElement('div');
        outro.id = 'dourek-ai-outro';
        outro.innerHTML = `
            <div style="width:92px;height:92px;border-radius:24px;background:#FFFFFF;display:flex;align-items:center;justify-content:center;box-shadow:0 16px 40px rgba(0,0,0,0.25)">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 160 160" width="76" height="76">
                    <rect width="160" height="160" rx="36" fill="#0F6E4C" />
                    <path d="M64 84A16 16 0 0 1 96 84M48 84A32 32 0 0 1 112 84M32 84A48 48 0 0 1 128 84" fill="none" stroke="#FFF" stroke-width="6" stroke-linecap="round" />
                    <circle cx="80" cy="84" r="6" fill="#E5383B" />
                    <line x1="24" y1="106" x2="136" y2="106" stroke="#FFF" stroke-opacity=".55" stroke-width="2.5" stroke-dasharray="4 6" />
                    <path d="M58 124L72 137L102 113" fill="none" stroke="#FFF" stroke-width="6" stroke-linecap="round" stroke-linejoin="round" />
                </svg>
            </div>
            <div style="font-size:44px;font-weight:800;letter-spacing:-0.5px">منصة «دورك» الرقمية</div>
            <div style="font-size:22px;font-weight:600;color:#A7F3D0">وقتك ثمين.. وموعدك مضمون بلا طابور وبلا انتظار</div>
            <div style="margin-top:8px;font-size:15px;color:rgba(255,255,255,0.8);border:1px solid rgba(255,255,255,0.25);padding:6px 18px;border-radius:9999px">
                مصلحة الوثائق البيومترية بالبلدية · Dourek
            </div>
        `;
        document.body.appendChild(outro);

        document.addEventListener('mousemove', (e) => {
            cursor.style.left = `${e.clientX}px`;
            cursor.style.top = `${e.clientY}px`;
        });
        document.addEventListener('mousedown', (e) => {
            cursor.classList.add('clicking');
            const ripple = document.createElement('div');
            ripple.className = 'dourek-click-ripple';
            ripple.style.left = `${e.clientX}px`;
            ripple.style.top = `${e.clientY}px`;
            document.body.appendChild(ripple);
            setTimeout(() => ripple.remove(), 600);
        });
        document.addEventListener('mouseup', () => {
            cursor.classList.remove('clicking');
        });

        window.__setDourekCaption = (badge, text) => {
            const b = document.getElementById('dourek-ai-caption-badge');
            const t = document.getElementById('dourek-ai-caption-text');
            if (b) b.textContent = badge;
            if (t) t.textContent = text;
        };
        window.__showDourekOutro = () => {
            document.getElementById('dourek-ai-outro')?.classList.add('visible');
        };
        window.__dourekPresenterReady = true;
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', mountOverlay);
    } else {
        mountOverlay();
    }
};

/* ======================== حركات المؤشر السلسة ======================== */

class Director {
    constructor(page) {
        this.page = page;
        this.mouseX = 640;
        this.mouseY = 420;
    }

    async setCaption(stepIndex, scene) {
        await this.page.waitForFunction(() => window.__dourekPresenterReady === true, null, { timeout: 10000 }).catch(() => {});
        await this.page.evaluate(
            ({ badge, text }) => window.__setDourekCaption?.(badge, text),
            { badge: `${stepIndex} / 10 · ${scene.title}`, text: scene.subtitle }
        );
    }

    /** موضع العنصر بعد توقف الصفحة عن الانزلاق */
    async settledBox(locator) {
        let previous = null;
        for (let i = 0; i < 40; i++) {
            const box = await locator.boundingBox();
            if (box && previous && Math.abs(box.y - previous.y) < 0.5 && Math.abs(box.x - previous.x) < 0.5) return box;
            previous = box;
            await sleep(70);
        }
        return previous;
    }

    /** انزلاق سلس ينتهي فعلًا قبل أن يتحرك المؤشر (انزلاق المتصفح قد يبدأ متأخرًا) */
    async scrollToCenter(locator) {
        await locator.evaluate(async (el) => {
            if (el.closest('header')) return;
            const from = window.scrollY;
            const rect = el.getBoundingClientRect();
            const max = document.documentElement.scrollHeight - window.innerHeight;
            const to = Math.max(0, Math.min(max, from + rect.top + rect.height / 2 - window.innerHeight / 2));
            const startedAt = performance.now();
            await new Promise((resolve) => {
                const tick = () => {
                    const t = Math.min(1, (performance.now() - startedAt) / 480);
                    const ease = t < 0.5 ? 2 * t * t : 1 - Math.pow(-2 * t + 2, 2) / 2;
                    window.scrollTo({ top: from + (to - from) * ease, behavior: 'instant' });
                    if (t < 1) requestAnimationFrame(tick);
                    else resolve();
                };
                tick();
            });
        });
    }

    async moveToLocator(locator, moveMs = 420) {
        await locator.waitFor({ state: 'visible', timeout: 12000 });
        let box = await this.settledBox(locator);
        // نُبقي الهدف بعيدًا عن الترويسة وعن شريط الشرح السفلي
        if (box && (box.y < 90 || box.y + box.height > 590)) {
            await this.scrollToCenter(locator);
            box = await this.settledBox(locator);
        }
        if (!box) return;
        // رأس المؤشر أسفل النص قليلًا حتى يبقى مقروءًا
        const targetX = box.x + box.width / 2;
        const targetY = box.y + box.height * 0.68;

        // الحركة محسوبة بالزمن لا بعدد الخطوات، فلا تبطؤ إن كان الجهاز مشغولًا
        const from = Date.now();
        for (let t = 0; t < 1;) {
            t = Math.min(1, (Date.now() - from) / moveMs);
            const ease = t < 0.5 ? 2 * t * t : 1 - Math.pow(-2 * t + 2, 2) / 2;
            await this.page.mouse.move(this.mouseX + (targetX - this.mouseX) * ease, this.mouseY + (targetY - this.mouseY) * ease);
            await sleep(10);
        }
        this.mouseX = targetX;
        this.mouseY = targetY;
    }

    async smoothClick(locator) {
        await this.moveToLocator(locator);
        await sleep(140);
        // إن تحرّك العنصر أثناء حركة المؤشر نلحق به حتى لا تقع النقرة خارجه
        const box = await this.settledBox(locator);
        const inside = box && this.mouseX >= box.x && this.mouseX <= box.x + box.width
            && this.mouseY >= box.y && this.mouseY <= box.y + box.height;
        if (!inside) await this.moveToLocator(locator, 200);
        await this.page.mouse.down();
        await sleep(90);
        await this.page.mouse.up();
        await sleep(220);
    }

    async smoothType(locator, text, charDelay = 60) {
        await this.smoothClick(locator);
        await locator.fill('');
        await locator.pressSequentially(text, { delay: charDelay });
        await sleep(180);
    }
}

/* ======================== 4. تصوير المشاهد العشرة متزامنةً مع الصوت ======================== */

/**
 * مسجّل شاشة بدقة 1920x1080 حقيقية. يمكن إيقافه مؤقتًا أثناء التحميل،
 * فيتوقف معه عدّاد الزمن ولا تظهر شاشات الانتظار في الفيديو.
 */
class Recorder {
    constructor() {
        this.latest = null;
        this.written = 0;
        this.activeMs = 0;
        this.resumedAt = null;
        this.encoder = spawn(ffmpegPath, [
            '-y', '-loglevel', 'error',
            '-f', 'image2pipe', '-c:v', 'mjpeg', '-framerate', String(FPS), '-i', 'pipe:0',
            '-vf', 'scale=1920:1080:out_range=tv,format=yuv420p',
            '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '19',
            RAW_VIDEO,
        ], { stdio: ['pipe', 'ignore', 'inherit'] });
        this.finished = new Promise((resolve, reject) => {
            this.encoder.once('error', reject);
            this.encoder.once('close', (code) => (code === 0 ? resolve() : reject(new Error('فشل ترميز الفيديو الخام.'))));
        });
        this.finished.catch(() => {});
    }

    async attach(page) {
        const session = await page.context().newCDPSession(page);
        session.on('Page.screencastFrame', (frame) => {
            session.send('Page.screencastFrameAck', { sessionId: frame.sessionId }).catch(() => {});
            this.flush(); // الإطار السابق بقي ظاهرًا حتى هذه اللحظة
            this.latest = Buffer.from(frame.data, 'base64');
        });
        await session.send('Page.startScreencast', { format: 'jpeg', quality: 92, maxWidth: 1920, maxHeight: 1080, everyNthFrame: 2 });
    }

    now() {
        return this.activeMs + (this.resumedAt === null ? 0 : Date.now() - this.resumedAt);
    }

    flush() {
        if (!this.latest) return;
        const due = Math.round((this.now() / 1000) * FPS);
        while (this.written < due) {
            this.encoder.stdin.write(this.latest);
            this.written += 1;
        }
    }

    pause() {
        if (this.resumedAt === null) return;
        this.flush();
        this.activeMs = this.now();
        this.resumedAt = null;
    }

    resume() {
        if (this.resumedAt === null) this.resumedAt = Date.now();
    }

    async stop() {
        this.pause();
        this.encoder.stdin.end();
        await this.finished;
    }
}

async function recordWalkthrough(audioScenes) {
    console.log('\n🎬 [2/4] تصوير خطوات المواطن حياً على واجهة «دورك» بدقة 1920x1080...');

    // نافذة 1280x720 بتكبير 1.5: الواجهة أكبر وأوضح للمشاهد، والصورة 1920x1080 دون تمويه
    const browser = await chromium.launch({
        headless: true,
        args: ['--force-device-scale-factor=1.5', '--window-size=1280,720', '--hide-scrollbars'],
    });
    const recorder = new Recorder();

    try {
        const context = await browser.newContext({ viewport: null, locale: 'ar-DZ', colorScheme: 'light' });
        await context.addInitScript(PRESENTER_INIT_SCRIPT, { burnSubtitles: BURN_SUBTITLES });

        const page = await context.newPage();
        page.setDefaultTimeout(20000);
        await recorder.attach(page);
        const director = new Director(page);
        const timeline = [];

        const loaded = () => page.waitForFunction(() => !document.querySelector('.animate-pulse.bg-slate-200, [aria-busy="true"]'));

        /**
         * مشهد واحد: ready يجهّز الشاشة والتسجيل متوقف، ثم action مع التعليق،
         * ثم exit (نقرة الانتقال) قرب نهاية الكلام حتى يبدأ المشهد التالي بلا فراغ.
         */
        async function runScene(index, { ready, action, exit, tailMs = 450 }) {
            const scene = audioScenes[index];
            console.log(`   ▶ تصوير ${scene.id}: ${scene.title}`);

            recorder.pause();
            await ready();
            await loaded();
            await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'instant' }));
            await director.setCaption(index + 1, scene);
            await sleep(700);
            recorder.resume();

            const startMs = recorder.now();
            const until = async (ms) => {
                const left = startMs + ms - recorder.now();
                if (left > 0) await sleep(left);
            };

            await action(scene.durationMs, until);
            if (exit) {
                await until(scene.durationMs - 900);
                await director.smoothClick(exit);
            }
            const overrun = recorder.now() - startMs - scene.durationMs;
            if (overrun > 1500) console.log(`     ⚠ الحركة أطول من التعليق بـ ${(overrun / 1000).toFixed(1)} ثانية`);
            await until(scene.durationMs + tailMs);
            timeline.push({ ...scene, startMs });
        }

        // رقم هاتف فريد لكل عملية تصوير لتفادي تكرار الحساب في قاعدة العرض
        const uniquePhone = `0559${String(Math.floor(100000 + Math.random() * 899999))}`;
        const button = (name) => page.getByRole('button', { name });
        const visible = (locator) => locator.waitFor({ state: 'visible' });

        // -------- المشهد 1: الصفحة الرئيسية --------
        const startBtn = page.getByRole('link', { name: 'ابدأ الحجز الآن' });
        await runScene(0, {
            ready: async () => {
                await page.goto(WEB_URL, { waitUntil: 'networkidle' });
                await visible(startBtn);
                await sleep(1800); // انتهاء حركات الدخول
            },
            action: async (dur, until) => {
                await until(dur * 0.28);
                await page.evaluate(() => window.scrollTo({ top: 430, behavior: 'smooth' }));
                await until(dur * 0.62);
                await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'smooth' }));
                await until(dur * 0.78);
                await director.moveToLocator(startBtn);
            },
            exit: startBtn,
        });

        // -------- المشهد 2: إنشاء حساب برقم الهاتف --------
        await runScene(1, {
            ready: () => visible(page.locator('#first_name')),
            action: async () => {
                await director.smoothType(page.locator('#first_name'), 'أمين', 45);
                await director.smoothType(page.locator('#last_name'), 'بن علي', 45);

                // تاريخ الميلاد: يوم / شهر / سنة
                await director.smoothType(page.locator('#birth_date'), '15', 50);
                await director.smoothClick(page.locator('#birth_date-month'));
                await page.locator('#birth_date-month').pressSequentially('3', { delay: 50 });
                await sleep(300);
                await page.keyboard.press('Enter');
                await director.smoothType(page.locator('input[aria-label="سنة الميلاد"]'), '1995', 50);

                // مكان الإقامة: الولاية ثم البلدية
                await director.smoothClick(page.locator('#reg_res_wilaya'));
                await page.locator('#reg_res_wilaya').pressSequentially('16', { delay: 60 });
                await sleep(300);
                await page.keyboard.press('Enter');
                await page.waitForSelector('#reg_res_commune:not([disabled])');
                await sleep(250);
                await director.smoothClick(page.locator('#reg_res_commune'));
                await director.smoothClick(page.locator('#reg_res_commune-opt-0'));

                // رقم الهاتف وكلمة المرور
                await director.smoothType(page.locator('#phone'), uniquePhone, 40);
                await director.smoothType(page.locator('#password'), 'Dourek@2027', 25);
                await director.smoothType(page.locator('#password_confirmation'), 'Dourek@2027', 25);
            },
            exit: page.locator('button[type="submit"]'),
        });

        // -------- المشهد 3: نافذة تأكيد تاريخ الميلاد --------
        await runScene(2, {
            ready: () => visible(button('نعم، متأكد')),
            action: async (dur, until) => until(dur * 0.8),
            exit: button('نعم، متأكد'),
        });

        // -------- المشهد 4: فضاء المواطن واختيار «استخراج وثيقة» --------
        const bookLink = page.locator('a[href="/citizen/book"]').first();
        const depositCard = page.locator('button:has-text("استخراج وثيقة")').first();
        await runScene(3, {
            ready: () => visible(bookLink),
            action: async (dur, until) => {
                await until(dur * 0.4);
                await director.smoothClick(bookLink);
                await visible(depositCard);
                await until(dur * 0.7);
                await director.moveToLocator(depositCard);
            },
            exit: depositCard,
        });

        // -------- المشهد 5: الخطوة 1 — نوع الوثيقة وسبب الطلب وأولوية BEM --------
        const idCard = page.locator('button:has-text("بطاقة التعريف الوطنية")').first();
        await runScene(4, {
            ready: () => visible(idCard),
            action: async (dur, until) => {
                await until(dur * 0.1);
                await director.smoothClick(idCard);
                await until(dur * 0.38);
                await director.smoothClick(page.locator('button:has-text("لأول مرة")').first());
                await until(dur * 0.55);
                await director.moveToLocator(page.locator('button:has-text("نعم، تلميذ مقبل")').first());
                await until(dur * 0.85);
                await director.smoothClick(page.locator('button:has-text("لا، مواطن عادي")').first());
            },
            exit: button('التالي'),
        });

        // -------- المشهد 6: الخطوة 2 — المعلومات المحفوظة والوثائق المطلوبة --------
        const documents = page.getByText(/يوم الموعد/).first();
        await runScene(5, {
            ready: () => visible(documents),
            action: async (dur, until) => {
                await until(dur * 0.24);
                await director.scrollToCenter(documents);
                await director.moveToLocator(documents);
                await until(dur * 0.85);
            },
            exit: button('التالي'),
        });

        // -------- المشهد 7: الخطوة 3 (الموعد) والخطوة 4 (المراجعة وتأكيد الحجز) --------
        const freeSlot = page.locator('button:not([disabled]):has-text("متاح")');
        await runScene(6, {
            ready: () => visible(freeSlot.first()),
            action: async (dur, until) => {
                await until(dur * 0.22);
                await director.smoothClick(freeSlot.first());
                await until(dur * 0.48);
                await director.smoothClick(button('التالي'));
                await visible(button('تأكيد الحجز'));
                await until(dur * 0.8);
            },
            exit: button('تأكيد الحجز'),
        });

        // -------- المشهد 8: شاشة النجاح ووصل الموعد ورمز QR --------
        const expandQr = page.locator('button[aria-label="تكبير رمز QR"]').first();
        await runScene(7, {
            ready: () => visible(expandQr),
            action: async (dur, until) => {
                await until(dur * 0.34);
                await director.smoothClick(expandQr);
                await until(dur * 0.68);
                await director.smoothClick(page.locator('button[aria-label="تصغير رمز QR"]').first());
                await until(dur * 0.78);
                await director.moveToLocator(button('تحميل وصل PDF'));
            },
            exit: page.locator('a[href="/citizen"]:has-text("العودة إلى فضائي")').first(),
        });

        // -------- المشهد 9: فضاء المواطن — الإشعارات ثم التأجيل والإلغاء --------
        const moreBtn = page.locator('button[aria-label="إجراءات أخرى"]').first();
        await runScene(8, {
            ready: () => visible(moreBtn),
            action: async (dur, until) => {
                await until(dur * 0.06);
                await director.moveToLocator(button('تفعيل الإشعارات على هذا الجهاز'));
                await until(dur * 0.38);
                await director.smoothClick(moreBtn);
                await sleep(400);
                await director.moveToLocator(page.getByText('تأجيل الموعد').last());
                await until(dur * 0.62);
                await director.moveToLocator(page.getByText('إلغاء الموعد').last());
            },
        });

        // -------- المشهد 10: حجز موعد استلام وثيقة جاهزة + بطاقة الختام --------
        // ندخل بحساب سلمى التجريبي (0550000002) لأن لديه وثيقة جاهزة، والتسجيل متوقف
        await runScene(9, {
            ready: async () => {
                const ok = await page.evaluate(async (apiUrl) => {
                    const res = await fetch(`${apiUrl}/login`, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                        body: JSON.stringify({ login: '0550000002', password: 'Demo@12345' }),
                    });
                    if (!res.ok) return false;
                    const data = await res.json();
                    localStorage.setItem('token', data.token);
                    localStorage.setItem('user', JSON.stringify(data.user));
                    return true;
                }, API_URL);
                if (!ok) throw new Error('تعذّر الدخول بالحساب التجريبي 0550000002.');
                await page.goto(`${WEB_URL}/citizen/book?kind=pickup`, { waitUntil: 'networkidle' });
                await visible(freeSlot.first());
            },
            action: async (dur, until) => {
                await until(dur * 0.16);
                await director.smoothClick(freeSlot.first());
                await until(dur * 0.32);
                await director.smoothClick(button('تأكيد موعد الاستلام'));
                await until(dur - 5200);
                await page.evaluate(() => window.__showDourekOutro?.());
            },
            tailMs: 1800,
        });

        await recorder.stop();
        return { rawVideoPath: RAW_VIDEO, timeline, totalDurationMs: recorder.now() };
    } catch (err) {
        recorder.encoder.kill();
        const shot = path.join(TEMP_DIR, 'failure.png');
        await browser.contexts()[0]?.pages()[0]?.screenshot({ path: shot }).catch(() => {});
        console.error(`   صورة الشاشة عند الفشل: ${shot}`);
        throw err;
    } finally {
        await browser.close();
    }
}

/* ======================== 5. دمج الصوت والفيديو وتصدير MP4 + SRT ======================== */

/** نص الترجمة كما يُنطق، بلا تشكيل */
function plainText(text) {
    return text
        .replace(/[\u064B-\u0652]/g, '')
        .replaceAll('Doorek', 'Dourek')
        .replace(/كيو آر/g, 'QR')
        .replace(/بي دي إف/g, 'PDF')
        .trim();
}

/** تقسيم الجملة الطويلة إلى أسطر ترجمة قصيرة بزمن متناسب مع طولها */
function splitCue({ startMs, endMs, text }, max = 75) {
    const lines = [];
    for (const word of plainText(text).split(/\s+/)) {
        const last = lines[lines.length - 1];
        if (last && `${last} ${word}`.length <= max) lines[lines.length - 1] = `${last} ${word}`;
        else lines.push(word);
    }
    const total = lines.reduce((sum, line) => sum + line.length, 0);
    let cursor = startMs;
    return lines.map((line) => {
        const from = cursor;
        cursor += ((endMs - startMs) * line.length) / total;
        return { startMs: from, endMs: cursor, text: line };
    });
}

function writeSrtFile(timeline, srtPath) {
    const cues = timeline.flatMap((item) => item.sentences
        .map((sentence, i, all) => ({
            ...sentence,
            endMs: Math.min(sentence.endMs, all[i + 1]?.startMs ?? item.durationMs),
        }))
        .flatMap((sentence) => splitCue(sentence))
        .map((cue) => ({ ...cue, startMs: cue.startMs + item.startMs, endMs: cue.endMs + item.startMs })));
    const blocks = cues.map((cue, idx) => `${idx + 1}\n${formatSrtTime(cue.startMs)} --> ${formatSrtTime(cue.endMs)}\n${cue.text}\n`);
    fs.writeFileSync(srtPath, blocks.join('\n'), 'utf8');
}

function renderFinalVideo(rawVideoPath, timeline, totalDurationMs) {
    console.log('\n🎞️ [3/4] مزامنة التعليق الصوتي ودمجه مع الفيديو بجودة 1080p Full HD...');

    const finalMp4 = path.join(OUTPUT_DIR, `dourek-citizen-guide-${VOICE_LANG}.mp4`);
    const finalAudioMp3 = path.join(OUTPUT_DIR, `dourek-voiceover-${VOICE_LANG}.mp3`);
    const srtPath = path.join(OUTPUT_DIR, `dourek-subtitles-${VOICE_LANG}.srt`);

    writeSrtFile(timeline, srtPath);

    // تجميع كافة المقاطع الصوتية وفق التوقيت الفعلي الدقيق لكل مشهد عبر فلتر adelay
    const inputArgs = [];
    const filterParts = [];
    const mixLabels = [];

    timeline.forEach((item, idx) => {
        inputArgs.push('-i', item.audioPath);
        const delay = Math.max(0, Math.round(item.startMs));
        filterParts.push(`[${idx}:a]adelay=${delay}|${delay},volume=1.0[a${idx}]`);
        mixLabels.push(`[a${idx}]`);
    });

    const totalSec = Math.ceil(totalDurationMs / 1000);
    const audioFilter = `${filterParts.join(';')};${mixLabels.join('')}amix=inputs=${timeline.length}:normalize=0,loudnorm=I=-16:TP=-1.5:LRA=11,aresample=48000,apad=whole_dur=${totalSec}[aout]`;

    // 1) إخراج المسار الصوتي الموحّد MP3
    const mixRes = spawnSync(
        ffmpegPath,
        [
            '-y',
            ...inputArgs,
            '-filter_complex', audioFilter,
            '-map', '[aout]',
            '-t', String(totalSec),
            '-c:a', 'libmp3lame',
            '-b:a', '192k',
            finalAudioMp3,
        ],
        { encoding: 'utf8' }
    );
    if (mixRes.status !== 0) {
        throw new Error(`فشل دمج المسار الصوتي:\n${mixRes.stderr}`);
    }

    // 2) دمج الفيديو الخام مع المسار الصوتي لإنتاج MP4 متوافق مع كافة المنصات
    const muxRes = spawnSync(
        ffmpegPath,
        [
            '-y',
            '-i', rawVideoPath,
            '-i', finalAudioMp3,
            '-c:v', 'copy',
            '-c:a', 'aac',
            '-b:a', '192k',
            '-movflags', '+faststart',
            '-shortest',
            finalMp4,
        ],
        { encoding: 'utf8' }
    );
    if (muxRes.status !== 0) {
        throw new Error(`فشل تصدير ملف الفيديو النهائي MP4:\n${muxRes.stderr}`);
    }

    console.log('\n✅ [4/4] اكتمل إنتاج الفيديو بنجاح!');
    console.log(`   📽️ الفيديو النهائي (MP4): ${finalMp4}`);
    console.log(`   🔊 التعليق الصوتي (MP3): ${finalAudioMp3}`);
    console.log(`   📝 ملف الترجمة (SRT):    ${srtPath}\n`);
}

/* ======================== نقطة الانطلاق ======================== */

async function main() {
    ensureDirs();
    const audioScenes = await prepareAllAudio();

    if (TTS_ONLY) {
        console.log(`\n✅ تم توليد جميع المقاطع الصوتية بنجاح في المجلد:\n   ${AUDIO_DIR}`);
        return;
    }

    const servers = await ensureServers();
    try {
        const { rawVideoPath, timeline, totalDurationMs } = await recordWalkthrough(audioScenes);
        renderFinalVideo(rawVideoPath, timeline, totalDurationMs);
    } finally {
        await servers.stop();
    }
}

main().catch((err) => {
    console.error('\n❌ حدث خطأ أثناء توليد الفيديو:\n', err.message || err);
    process.exit(1);
});
