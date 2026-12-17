<template>
    <section class="lights" :class="{ revealed: finished, bloom: fresh }">
        <img v-if="photo && !failed" class="portrait" :src="photo" alt="" :style="portrait" @error="failed = true" />
        <div class="veil" />
        <canvas ref="canvas" aria-hidden="true" />
        <div class="dedication">
            <p>{{ finished ? '谢谢你们，点亮了我们的今天。' : '今晚，有你们在，才完整。' }}</p>
            <h1>{{ names }}</h1>
            <p class="date">{{ date }}</p>
        </div>
        <div class="tally"><strong>{{ count }}</strong> 束光<span v-if="!finished"> · 轻触手机，点亮此刻</span></div>
    </section>
</template>
<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'
const props = defineProps<{
    names: string; photo: string; date: string; state?: Record<string, unknown> | null
    finished: boolean; now: number
}>()
const count = computed(() => Number(props.state?.light_count || 0))
const age = computed(() => props.now - Number(props.state?.revealed_at_ms || 0))
const fresh = computed(() => props.finished && age.value >= 0 && age.value < 3200)
const failed = ref(false)
const portrait = computed(() => {
    const ratio = props.finished ? 1 : Math.min(.85, count.value / Math.max(1, Number(props.state?.target || 1)) * .85)
    return { opacity: props.finished ? 1 : .12 + ratio * .82, filter: 'blur(' + (1 - ratio) * 16 + 'px)' }
})
const canvas = ref<HTMLCanvasElement>()
let frame = 0
let observer: ResizeObserver | undefined
onMounted(() => {
    const el = canvas.value
    const ctx = el?.getContext('2d')
    if (!el || !ctx) return
    const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches || navigator.hardwareConcurrency <= 4
    const resize = () => {
        const scale = Math.min(1, 1920 / Math.max(1, el.clientWidth))
        el.width = el.clientWidth * scale
        el.height = el.clientHeight * scale
    }
    observer = new ResizeObserver(resize)
    observer.observe(el)
    resize()
    let last = 0
    let seen = count.value
    const rays: { start: number; angle: number }[] = []
    function paint(time: number) {
        if (!el || !ctx) return
        frame = requestAnimationFrame(paint)
        if (time - last < (reduced ? 85 : 32)) return
        last = time
        const cx = el.width / 2, cy = el.height / 2
        ctx.clearRect(0, 0, el.width, el.height)
        const pulse = fresh.value && !reduced ? Math.min(1, age.value / 2800) : 1
        const radius = pulse < .25 ? 1 - pulse * 4 : Math.sin((pulse - .25) * Math.PI / 1.5) * 1.55
        for (let i = 0; i < (reduced ? 35 : 110) + Math.min(count.value, reduced ? 10 : 90); i++) {
            const angle = i * 2.39996 + (reduced ? 0 : time / 95000)
            const r = Math.sqrt(((i * 97) % 211) / 211) * (fresh.value ? radius : 1.2)
            const x = cx + cx * r * Math.cos(angle), y = cy + cy * r * Math.sin(angle)
            const size = (i % 5 + 2) * (fresh.value ? 1.8 : 1)
            const halo = ctx.createRadialGradient(x, y, 0, x, y, size)
            halo.addColorStop(0, '#fff9dd')
            halo.addColorStop(.24, '#ffdc9ea6')
            halo.addColorStop(1, '#ffc56a00')
            ctx.fillStyle = halo
            ctx.fillRect(x - size, y - size, size * 2, size * 2)
        }
        if (reduced) return
        for (let i = seen; i < count.value && rays.length < 24; i++) rays.push({ start: time, angle: i * 2.39996 })
        seen = count.value
        while (rays.length && time - rays[0].start >= 1000) rays.shift()
        for (const ray of rays) {
            const f = 1 - (time - ray.start) / 1000
            const x = Math.cos(ray.angle) * cx, y = Math.sin(ray.angle) * cy
            const start = f * f, end = Math.min(1, start + .3)
            const trail = ctx.createLinearGradient(cx+x*start, cy+y*start, cx+x*end, cy+y*end)
            trail.addColorStop(0, '#fff0b4')
            trail.addColorStop(1, '#ffb04700')
            ctx.strokeStyle = trail
            ctx.lineWidth = 3
            ctx.beginPath()
            ctx.moveTo(cx+x*start, cy+y*start)
            ctx.lineTo(cx+x*end, cy+y*end)
            ctx.stroke()
        }
    }
    frame = requestAnimationFrame(paint)
})
onUnmounted(() => { cancelAnimationFrame(frame); observer?.disconnect() })
</script>
<style scoped>
.lights { position:absolute; inset:0; overflow:hidden; display:grid; place-items:center; text-align:center; background:radial-gradient(ellipse at center,#51341f,#100d0b 72%); color:#fff5dc; isolation:isolate; container-type:size; }
.portrait, canvas,.veil { position:absolute; inset:0; width:100%; height:100%; z-index:-1; }
.portrait { object-fit:cover; transition:opacity .75s, filter .75s; }
.revealed .portrait { object-fit:contain; }
.veil { background:linear-gradient(0deg,#110c09dd,transparent 60%); }
.dedication { text-shadow:0 2px 28px #170f0c; transition:transform 1.5s; }
h1 { font:500 min(8cqw,12cqh) 'Songti SC',SimSun,serif; margin:3cqh 0; letter-spacing:.1em; }
p,.tally { font:400 3.5cqh 'Songti SC',SimSun,serif; margin:0; letter-spacing:.14em; }
.date { font:400 2.3cqh Georgia,serif; letter-spacing:.38em; }
.tally { position:absolute; bottom:5cqh; color:#f4d3a2; }
strong { font:500 5cqh Georgia,serif; }
.revealed .dedication { transform:translateY(21cqh); }
.revealed h1 { font-size:7cqh; }
.bloom .portrait { animation:develop 2.6s both; }
@keyframes develop { 0% { filter:blur(10px); opacity:.25; } 34% { filter:brightness(1.6); } 100% { filter:none; } }
@media(prefers-reduced-motion:reduce) { .lights * { animation:none!important; transition:none!important; } }
</style>
