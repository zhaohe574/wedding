<template>
    <div class="upload">
        <el-upload
            v-model:file-list="fileList"
            ref="uploadRefs"
            :action="action"
            :multiple="multiple"
            :limit="limit"
            :show-file-list="false"
            :headers="headers"
            :data="data"
            :on-progress="handleProgress"
            :on-success="handleSuccess"
            :on-exceed="handleExceed"
            :on-error="handleError"
            :before-upload="handleBeforeUpload"
            :accept="getAccept"
        >
            <slot />
        </el-upload>
        <el-dialog
            v-if="showProgress && fileList.length"
            v-model="visible"
            title="上传进度"
            :close-on-click-modal="false"
            width="500px"
            :modal="false"
            @close="handleClose"
        >
            <div class="file-list p-4">
                <template v-for="(item, index) in fileList" :key="index">
                    <div class="mb-5">
                        <div>{{ item.name }}</div>
                        <div class="flex-1">
                            <el-progress :percentage="parseInt(item.percentage)" />
                        </div>
                        <div
                            v-if="type === 'audio' && parseInt(item.percentage) >= 100"
                            class="audio-decoding-tip"
                        >
                            波形解析中…
                        </div>
                    </div>
                </template>
            </div>
        </el-dialog>
    </div>
</template>

<script lang="ts">
import type { ElUpload } from 'element-plus'
import { computed, defineComponent, ref, shallowRef } from 'vue'

import { fileSaveAudioMeta } from '@/api/file'
import config from '@/config'
import { RequestCodeEnum } from '@/enums/requestEnums'
import useAppStore from '@/stores/modules/app'
import useUserStore from '@/stores/modules/user'
import { decodeAudioFromFile, type DecodedAudioWaveform } from '@/utils/audio-waveform'
import feedback from '@/utils/feedback'

type AudioDecodeResult =
    | { ok: true; data: DecodedAudioWaveform }
    | { ok: false; error: string }

export default defineComponent({
    components: {},
    props: {
        // 上传文件类型
        type: {
            type: String,
            default: 'image'
        },
        // 是否支持多选
        multiple: {
            type: Boolean,
            default: true
        },
        // 多选时最多选择几条
        limit: {
            type: Number,
            default: 10
        },
        // 上传时的额外参数
        data: {
            type: Object,
            default: () => ({})
        },
        // 是否显示上传进度
        showProgress: {
            type: Boolean,
            default: false
        }
    },
    emits: ['change', 'error', 'success', 'allSuccess', 'audio-busy'],
    setup(props, { emit }) {
        const userStore = useUserStore()
        const appStore = useAppStore()
        const uploadRefs = shallowRef<InstanceType<typeof ElUpload>>()
        const action = computed(() => `${config.baseUrl}${config.urlPrefix}/upload/${props.type}`)
        const headers = computed(() => ({
            token: userStore.token,
            version: appStore.config.version
        }))
        const visible = ref(false)
        const fileList = ref<any[]>([])

        // 本地音频波形解码与 HTTP 上传并行：File -> 解码 Promise
        const audioDecodeMap = new WeakMap<File, Promise<AudioDecodeResult>>()
        // 已计入繁忙数的文件，避免重复递减
        const audioBusyFiles = new WeakSet<File>()
        let audioBusyCount = 0

        const syncAudioBusy = (delta: number) => {
            audioBusyCount = Math.max(0, audioBusyCount + delta)
            emit('audio-busy', audioBusyCount > 0)
        }

        const markAudioBusy = (rawFile?: File) => {
            if (!rawFile || audioBusyFiles.has(rawFile)) return
            audioBusyFiles.add(rawFile)
            syncAudioBusy(1)
        }

        const releaseAudioBusy = (rawFile?: File) => {
            if (!rawFile || !audioBusyFiles.has(rawFile)) return
            audioBusyFiles.delete(rawFile)
            syncAudioBusy(-1)
        }

        const handleBeforeUpload = (rawFile: File) => {
            if (props.type !== 'audio') {
                return true
            }
            audioDecodeMap.set(
                rawFile,
                decodeAudioFromFile(rawFile)
                    .then((data) => ({ ok: true as const, data }))
                    .catch((error) => ({
                        ok: false as const,
                        error: error?.message || '波形解析失败'
                    }))
            )
            markAudioBusy(rawFile)
            return true
        }

        const attachAudioMeta = async (response: any, rawFile?: File) => {
            const pending = rawFile ? audioDecodeMap.get(rawFile) : undefined
            if (!pending || !rawFile) return
            audioDecodeMap.delete(rawFile)
            if (response.code != RequestCodeEnum.SUCCESS || !response.data?.id) return
            const result = await pending
            if (result.ok) {
                const decoded = result.data
                response.data.duration_sec = decoded.durationSec
                response.data.waveform_peaks = decoded.peaks
                response.data.waveform_status = 'ready'
                try {
                    await fileSaveAudioMeta({
                        id: Number(response.data.id),
                        duration_sec: decoded.durationSec,
                        waveform_peaks: decoded.peaks,
                        waveform_status: 'ready'
                    })
                } catch {
                    // 素材元数据保存失败不阻断上传结果与本地波形
                }
            } else {
                response.data.waveform_decode_error = result.error
            }
        }

        const handleProgress = () => {
            visible.value = true
        }
        let uploadLen = 0
        const handleSuccess = async (response: any, file: any) => {
            if (props.type === 'audio') {
                const rawFile = file?.raw as File | undefined
                try {
                    await attachAudioMeta(response, rawFile)
                } finally {
                    releaseAudioBusy(rawFile)
                }
            }
            uploadLen++
            if (uploadLen == fileList.value.length) {
                uploadLen = 0
                fileList.value = []
                emit('allSuccess')
            }
            emit('change', file)
            if (response.code == RequestCodeEnum.SUCCESS) {
                emit('success', response)
            }
            if (response.code == RequestCodeEnum.FAIL && response.msg) {
                feedback.msgError(response.msg)
            }
        }
        const handleError = (event: any, file: any) => {
            if (props.type === 'audio') {
                releaseAudioBusy(file?.raw as File | undefined)
            }
            uploadLen++
            if (uploadLen == fileList.value.length) {
                uploadLen = 0
                fileList.value = []
                emit('allSuccess')
            }
            feedback.msgError(`${file.name}文件上传失败`)
            uploadRefs.value?.abort(file)
            visible.value = false
            emit('change', file)
            emit('error', file)
        }
        const handleExceed = () => {
            feedback.msgError(`超出上传上限${props.limit}，请重新上传`)
        }
        const handleClose = () => {
            fileList.value = []
            visible.value = false
        }

        const getAccept = computed(() => {
            switch (props.type) {
                case 'image':
                    return '.jpg,.png,.gif,.jpeg,.ico'
                case 'video':
                    return '.wmv,.avi,.mpg,.mpeg,.3gp,.mov,.mp4,.flv,.rmvb,.mkv'
                case 'audio':
                    return '.mp3,.m4a,.wav,.aac,.ogg,audio/*'
                default:
                    return '*'
            }
        })
        return {
            uploadRefs,
            action,
            headers,
            visible,
            fileList,
            getAccept,
            handleBeforeUpload,
            handleProgress,
            handleSuccess,
            handleError,
            handleExceed,
            handleClose
        }
    }
})
</script>

<style lang="scss" scoped>
.audio-decoding-tip {
    @apply text-xs text-tx-secondary mt-1;
}
</style>
