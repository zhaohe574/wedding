<template>
    <div class="workspace">
        <div class="workspace__bar">
            <div class="workspace__selector">
                <el-select
                    v-model="selectedOrderId"
                    class="workspace__order-select"
                    filterable
                    remote
                    clearable
                    :remote-method="handleOrderSearch"
                    :loading="orderSearching"
                    placeholder="搜索订单号 / 联系人 / 地址"
                    @change="handleOrderChange"
                >
                    <el-option
                        v-for="row in orderOptions"
                        :key="row.order_id"
                        :label="orderOptionLabel(row)"
                        :value="row.order_id"
                    />
                </el-select>
                <div v-if="detail" class="workspace__badges">
                    <el-tag size="small" effect="plain">
                        {{ detail.order.order_status_text }}
                    </el-tag>
                    <el-tag size="small" effect="plain">
                        V{{ detail.program?.version_no || 0 }}
                    </el-tag>
                    <el-tag size="small" :type="ceremonyTagType">
                        {{ ceremonyStatusText }}
                    </el-tag>
                </div>
            </div>

            <div v-if="detail" class="workspace__actions">
                <el-select
                    v-model="selectedFlowId"
                    class="workspace__flow-select"
                    filterable
                    clearable
                    placeholder="选择整场母版"
                >
                    <el-option
                        v-for="flow in flows"
                        :key="flow.id"
                        :label="flow.style_tag ? `${flow.tpl_name} · ${flow.style_tag}` : flow.tpl_name"
                        :value="flow.id"
                    />
                </el-select>
                <el-button
                    type="primary"
                    :loading="applying"
                    :disabled="!selectedFlowId"
                    @click="handleApplyFlow"
                >
                    60 秒套用母版
                </el-button>
                <el-button :loading="savingProgram" @click="handleSaveProgram">保存草稿</el-button>
                <el-button type="success" :loading="publishing" @click="handlePublish">
                    发布给新人
                </el-button>
                <el-button plain @click="openPadDialog">场控音控码</el-button>
                <el-button plain @click="openTemplateDialog">反存为母版</el-button>
                <el-button plain @click="openMemorialDialog">声音纪念卡</el-button>
                <el-button plain @click="printVisible = true">导出 A4 流程单</el-button>
            </div>
        </div>

        <el-empty v-if="!detail && !loading" description="选择订单开始装配" />

        <div v-else v-loading="loading" class="workspace__grid">
            <!-- 左栏：新人信息与避讳红线 -->
            <el-card shadow="never" class="panel panel--meta">
                <template #header>
                    <div class="panel__header">
                        <span class="panel__title">新人信息</span>
                        <el-button
                            link
                            type="primary"
                            :loading="syncing"
                            :disabled="!selectedOrderId"
                            @click="handleSyncQuestionnaire"
                        >
                            从问卷重新吸取
                        </el-button>
                    </div>
                </template>

                <el-form label-position="top" size="small" class="meta-form">
                    <div class="meta-form__row">
                        <el-form-item label="新郎姓名">
                            <el-input v-model="metaForm.groom_name" placeholder="新郎姓名" />
                        </el-form-item>
                        <el-form-item label="新郎注音">
                            <el-input v-model="metaForm.groom_pinyin" placeholder="Zhang Wei" />
                        </el-form-item>
                    </div>
                    <div class="meta-form__row">
                        <el-form-item label="新娘姓名">
                            <el-input v-model="metaForm.bride_name" placeholder="新娘姓名" />
                        </el-form-item>
                        <el-form-item label="新娘注音">
                            <el-input v-model="metaForm.bride_pinyin" placeholder="Li Na" />
                        </el-form-item>
                    </div>
                    <el-form-item label="男方父母">
                        <el-input v-model="metaForm.groom_parents" placeholder="父母姓名" />
                    </el-form-item>
                    <el-form-item label="女方父母">
                        <el-input v-model="metaForm.bride_parents" placeholder="父母姓名" />
                    </el-form-item>
                </el-form>

                <el-collapse v-if="questionnaireAnswers.length" v-model="questionnaireOpen">
                    <el-collapse-item title="问卷关键问答" name="qa">
                        <div
                            v-for="(row, index) in questionnaireAnswers"
                            :key="`${row.title}-${index}`"
                            class="qa-row"
                        >
                            <div class="qa-row__head">
                                <span class="qa-row__cat">{{ row.category }}</span>
                                <span class="qa-row__title">{{ row.title }}</span>
                            </div>
                            <div class="qa-row__answer">{{ row.answer }}</div>
                        </div>
                    </el-collapse-item>
                </el-collapse>

                <div class="section">
                    <div class="section__head">
                        <span class="section__title">避讳红线</span>
                        <el-button link type="primary" @click="addTaboo">新增</el-button>
                    </div>
                    <div v-if="!tabooAlerts.length" class="section__empty">暂无避讳项</div>
                    <div
                        v-for="(item, index) in tabooAlerts"
                        :key="index"
                        class="taboo-card"
                    >
                        <div class="taboo-card__head">
                            <el-input v-model="item.title" size="small" placeholder="避讳标题" />
                            <el-button
                                link
                                type="danger"
                                @click="tabooAlerts.splice(index, 1)"
                            >
                                删除
                            </el-button>
                        </div>
                        <el-input
                            v-model="item.content"
                            type="textarea"
                            :rows="2"
                            size="small"
                            placeholder="禁提内容与替代说法"
                        />
                    </div>
                </div>

                <div class="section">
                    <div class="section__head">
                        <span class="section__title">VIP / 证婚人头衔</span>
                        <el-button link type="primary" @click="addVipTitle">新增</el-button>
                    </div>
                    <div v-if="!vipTitles.length" class="section__empty">暂无头衔</div>
                    <div v-for="(item, index) in vipTitles" :key="index" class="vip-row">
                        <div class="vip-row__inputs">
                            <el-input v-model="item.name" size="small" placeholder="姓名" />
                            <el-input v-model="item.pinyin" size="small" placeholder="注音" />
                            <el-input v-model="item.title" size="small" placeholder="头衔" />
                            <el-input v-model="item.note" size="small" placeholder="备注" />
                        </div>
                        <el-button link type="danger" @click="vipTitles.splice(index, 1)">
                            删除
                        </el-button>
                    </div>
                </div>

                <div class="section">
                    <div class="section__head">
                        <span class="section__title">铁三角同场成员</span>
                    </div>
                    <div class="crew-list">
                        <div
                            v-for="member in crewMembers"
                            :key="`${member.source}-${member.staff_id}`"
                            class="crew-row"
                        >
                            <span class="crew-row__name">{{ member.name || `#${member.staff_id}` }}</span>
                            <el-tag size="small" effect="plain">
                                {{ crewRoleLabel(member.role) }}
                            </el-tag>
                            <span v-if="member.source === 'order'" class="crew-row__badge">订单</span>
                        </div>
                    </div>
                    <div v-if="teamCandidates.length" class="candidate-list">
                        <div
                            v-for="member in teamCandidates"
                            :key="member.staff_id"
                            class="candidate-row"
                        >
                            <el-checkbox
                                :model-value="isCandidateChecked(member.staff_id)"
                                @change="(value) => toggleCandidate(member, Boolean(value))"
                            >
                                {{ member.name || `#${member.staff_id}` }}
                            </el-checkbox>
                            <el-select
                                class="candidate-row__role"
                                size="small"
                                :disabled="!isCandidateChecked(member.staff_id)"
                                :model-value="candidateRole(member.staff_id)"
                                @change="(value) => updateCollaboratorRole(member.staff_id, String(value))"
                            >
                                <el-option
                                    v-for="(label, value) in WEDDING_CREW_ROLE_LABEL"
                                    :key="value"
                                    :label="label"
                                    :value="value"
                                />
                            </el-select>
                        </div>
                    </div>
                </div>

                <el-button
                    type="primary"
                    class="panel__save"
                    :loading="savingMeta"
                    @click="handleSaveMeta"
                >
                    保存主舱信息
                </el-button>
            </el-card>

            <!-- 中栏：仪式与听觉彩排编排器 -->
            <el-card shadow="never" class="panel panel--program">
                <template #header>
                    <div class="panel__header">
                        <span class="panel__title">仪式与听觉彩排</span>
                        <el-input
                            v-model="programTitle"
                            size="small"
                            class="program-title"
                            placeholder="流程标题"
                        />
                    </div>
                </template>

                <el-tabs v-model="activeTab" class="program-tabs">
                    <el-tab-pane label="仪式与听觉彩排" name="program">
                        <div v-for="(act, actIndex) in acts" :key="act.act_code" class="act">
                            <div class="act__head">
                                <el-tag effect="plain">{{ actLabel(act.act_code) }}</el-tag>
                                <el-input
                                    v-model="act.act_title"
                                    size="small"
                                    class="act__title"
                                    placeholder="幕次标题"
                                />
                                <el-select
                                    :model-value="''"
                                    size="small"
                                    class="act__insert"
                                    filterable
                                    placeholder="从环节积木库插入"
                                    @change="(value) => insertLibraryBlock(actIndex, Number(value))"
                                >
                                    <el-option
                                        v-for="block in blocksForAct(act.act_code)"
                                        :key="block.id"
                                        :label="block.block_title"
                                        :value="block.id"
                                    />
                                </el-select>
                                <el-button link type="primary" @click="addAudioBlock(actIndex)">
                                    新增音频块
                                </el-button>
                            </div>

                            <div v-if="!act.audio_blocks.length" class="act__empty">
                                暂无音频块，可先新增音频块或插入环节积木
                            </div>

                            <div
                                v-for="(block, blockIndex) in act.audio_blocks"
                                :key="blockIndex"
                                class="block"
                            >
                                <div class="block__head">
                                    <el-select
                                        :model-value="block.track_id || undefined"
                                        class="block__track"
                                        size="small"
                                        filterable
                                        clearable
                                        placeholder="主曲"
                                        @update:model-value="
                                            (value) => changeMainTrack(actIndex, blockIndex, value)
                                        "
                                    >
                                        <el-option
                                            v-for="track in tracks"
                                            :key="track.id"
                                            :label="track.title"
                                            :value="track.id"
                                        />
                                    </el-select>
                                    <el-select
                                        :model-value="block.candidate_track_ids"
                                        class="block__candidates"
                                        size="small"
                                        multiple
                                        filterable
                                        collapse-tags
                                        placeholder="备选曲（新人自助换歌）"
                                        @update:model-value="
                                            (value) => updateCandidates(block, value)
                                        "
                                    >
                                        <el-option
                                            v-for="track in tracks"
                                            :key="track.id"
                                            :label="track.title"
                                            :value="track.id"
                                        />
                                    </el-select>
                                    <el-button
                                        link
                                        type="danger"
                                        @click="removeAudioBlock(actIndex, blockIndex)"
                                    >
                                        移除音频块
                                    </el-button>
                                </div>

                                <div class="block__scenes">
                                    <div
                                        v-for="(scene, sceneIndex) in block.scenes"
                                        :key="scene.scene_no"
                                        class="scene-editor"
                                        :class="{
                                            'is-flagged':
                                                Boolean(scene.couple_comment) ||
                                                scene.confirm_status !== 'pending'
                                        }"
                                    >
                                        <div class="scene-editor__head">
                                            <span class="scene-editor__no">{{ scene.scene_no }}</span>
                                            <el-input
                                                v-model="scene.title"
                                                size="small"
                                                class="scene-editor__title"
                                                placeholder="环节标题"
                                            />
                                            <el-button
                                                link
                                                :disabled="sceneIndex === 0"
                                                @click="moveScene(block, sceneIndex, -1)"
                                            >
                                                ↑
                                            </el-button>
                                            <el-button
                                                link
                                                :disabled="sceneIndex === block.scenes.length - 1"
                                                @click="moveScene(block, sceneIndex, 1)"
                                            >
                                                ↓
                                            </el-button>
                                            <el-button
                                                link
                                                type="danger"
                                                @click="block.scenes.splice(sceneIndex, 1)"
                                            >
                                                删除
                                            </el-button>
                                        </div>

                                        <div v-if="scene.couple_comment" class="scene-editor__comment">
                                            新人批注：{{ scene.couple_comment }}
                                        </div>
                                        <div
                                            v-else-if="scene.confirm_status !== 'pending'"
                                            class="scene-editor__confirm"
                                        >
                                            新人已处理：{{ sceneConfirmLabel(scene.confirm_status) }}
                                        </div>

                                        <el-input
                                            v-model="scene.action_prompt"
                                            type="textarea"
                                            :rows="2"
                                            size="small"
                                            placeholder="动作提示"
                                        />

                                        <div class="scene-editor__cue">
                                            <el-input-number
                                                v-model="scene.cue_sec"
                                                :min="0"
                                                :controls="false"
                                                size="small"
                                                class="scene-editor__sec"
                                            />
                                            <el-input
                                                v-model="scene.cue_button_label"
                                                size="small"
                                                placeholder="Cue 芯片文案，如 父亲托付"
                                            />
                                        </div>

                                        <material-picker v-model="scene.mood_image_url" :limit="1" />

                                        <div class="scene-editor__mc">
                                            <el-input
                                                v-model="scene.mc_design"
                                                type="textarea"
                                                :rows="3"
                                                placeholder="主持文案设计"
                                            />
                                            <el-select
                                                :model-value="''"
                                                size="small"
                                                class="scene-editor__vars"
                                                placeholder="插入变量"
                                                @change="(value) => appendVariable(scene, String(value))"
                                            >
                                                <el-option
                                                    v-for="variable in templateVariables"
                                                    :key="variable"
                                                    :label="variable.replace(/[{}]/g, '')"
                                                    :value="variable"
                                                />
                                            </el-select>
                                        </div>

                                        <div class="scene-editor__director">
                                            <el-input
                                                v-model="scene.director_cue.standby_tip"
                                                size="small"
                                                placeholder="候场"
                                            />
                                            <el-input
                                                v-model="scene.director_cue.light_tip"
                                                size="small"
                                                placeholder="灯光"
                                            />
                                            <el-input
                                                v-model="scene.director_cue.mic_tip"
                                                size="small"
                                                placeholder="麦克风"
                                            />
                                            <el-select
                                                v-model="scene.director_cue.prop_tags"
                                                size="small"
                                                multiple
                                                filterable
                                                allow-create
                                                default-first-option
                                                placeholder="道具标签"
                                            />
                                        </div>
                                    </div>

                                    <el-button link type="primary" @click="addScene(block)">
                                        新增空白场景
                                    </el-button>
                                </div>
                            </div>
                        </div>
                    </el-tab-pane>
                    <el-tab-pane label="全天时间轴" name="timeline">
                        <TimelineTabPanel
                            :order-id="Number(selectedOrderId) || 0"
                            :day-plan-templates="dayPlanTemplates"
                        />
                    </el-tab-pane>
                    <el-tab-pane label="物资与致辞" name="materials">
                        <MaterialsSpeechTabPanel
                            :order-id="Number(selectedOrderId) || 0"
                            :day-plan-templates="dayPlanTemplates"
                        />
                    </el-tab-pane>
                </el-tabs>
            </el-card>

            <!-- 右栏：实时手机黑金预览 -->
            <div class="workspace__preview">
                <PhoneRehearsalPreview
                    :workspace="detail?.workspace || null"
                    :order-summary="orderSummary"
                    :acts="acts"
                    :program-title="programTitle"
                />
            </div>
        </div>

        <el-dialog v-model="publishVisible" title="已发布给新人" width="560px">
            <div class="publish-panel">
                <div class="publish-panel__label">分享令牌</div>
                <div class="publish-panel__row">
                    <code class="publish-panel__code">{{ publishToken }}</code>
                    <el-button size="small" @click="copyText(publishToken, '令牌已复制')">
                        一键复制
                    </el-button>
                </div>
                <div class="publish-panel__label">小程序听觉彩排路径</div>
                <div class="publish-panel__row">
                    <code class="publish-panel__code">{{ publishSharePath }}</code>
                    <el-button size="small" @click="copyText(publishSharePath, '路径已复制')">
                        一键复制
                    </el-button>
                </div>
            </div>
            <template #footer>
                <el-button type="primary" @click="publishVisible = false">完成</el-button>
            </template>
        </el-dialog>

        <el-dialog v-model="padDialogVisible" title="场控音控码" width="460px">
            <div class="pad-panel">
                <div class="pad-panel__code">{{ padCode || '尚未生成' }}</div>
                <div class="pad-panel__meta">
                    <span v-if="padCode">有效期至 {{ padExpireText }} · 区分大小写</span>
                    <span v-else>生成后可在酒店电脑浏览器免登录打开音控台</span>
                </div>
                <div class="pad-panel__row">
                    <el-select v-model="padTtl" size="small" :disabled="padGenerating">
                        <el-option label="12 小时" :value="12" />
                        <el-option label="24 小时" :value="24" />
                        <el-option label="48 小时" :value="48" />
                    </el-select>
                    <el-button
                        type="primary"
                        size="small"
                        :loading="padGenerating"
                        @click="handleGeneratePadCode"
                    >
                        {{ padCode ? '刷新口令' : '生成口令' }}
                    </el-button>
                </div>
                <div v-if="padCode" class="pad-panel__link">
                    <code class="pad-panel__path">{{ padWebUrl }}</code>
                </div>
                <div class="pad-panel__row">
                    <el-button size="small" :disabled="!padCode" @click="copyText(padCode, '口令已复制')">
                        复制 8 位口令
                    </el-button>
                    <el-button size="small" :disabled="!padCode" @click="copyText(padWebUrl, '独立音控台链接已复制')">
                        复制独立音控台链接
                    </el-button>
                    <el-button size="small" :disabled="!padCode" @click="openSoundpad">
                        新窗口打开 Web 音控台
                    </el-button>
                </div>
            </div>
            <template #footer>
                <el-button type="primary" @click="padDialogVisible = false">完成</el-button>
            </template>
        </el-dialog>

        <el-dialog v-model="templateDialogVisible" title="反存为母版" width="460px">
            <el-form label-position="top" size="small">
                <el-form-item label="母版名称">
                    <el-input v-model="templateName" placeholder="例如：户外草坪仪式 · 高光版" />
                </el-form-item>
                <el-form-item label="风格标签">
                    <el-input v-model="templateStyleTag" placeholder="例如：温馨 / 轻奢 / 户外" />
                </el-form-item>
            </el-form>
            <template #footer>
                <el-button @click="templateDialogVisible = false">取消</el-button>
                <el-button
                    type="primary"
                    :loading="templateSaving"
                    :disabled="!templateName.trim()"
                    @click="handleSaveAsTemplate"
                >
                    一键沉淀母版
                </el-button>
            </template>
        </el-dialog>

        <el-dialog v-model="memorialDialogVisible" title="声音纪念卡" width="560px">
            <div class="memorial-panel">
                <div class="memorial-panel__status">
                    <el-tag size="small" :type="memorialTagType">{{ memorialStatusText }}</el-tag>
                    <span v-if="memorialPublishedText" class="memorial-panel__time">
                        点亮于 {{ memorialPublishedText }}
                    </span>
                </div>
                <div class="memorial-panel__hint">
                    {{
                        memorialStatus === 'published'
                            ? '已点亮发给新人，可继续补照后再次保存并重新点亮'
                            : memorialStatus === 'draft'
                            ? '待补照草稿：补传现场美照后一键点亮发给新人'
                            : '未创建：上传现场美照即可生成纪念卡草稿'
                    }}
                </div>
                <material-picker v-model="memorialPhotos" :limit="9" />
                <div class="memorial-panel__actions">
                    <el-button :loading="memorialSaving" @click="handleSaveMemorialPhotos">
                        保存美照
                    </el-button>
                    <el-button
                        type="success"
                        :loading="memorialPublishing"
                        :disabled="!memorialPhotos.length"
                        @click="handlePublishMemorial"
                    >
                        一键点亮发给新人
                    </el-button>
                </div>
                <div v-if="memorialSharePath" class="publish-panel__row">
                    <code class="publish-panel__code">{{ memorialSharePath }}</code>
                    <el-button size="small" @click="copyText(memorialSharePath, '路径已复制')">
                        一键复制
                    </el-button>
                </div>
            </div>
            <template #footer>
                <el-button type="primary" @click="memorialDialogVisible = false">完成</el-button>
            </template>
        </el-dialog>

        <CeremonyPrintSheet
            v-model="printVisible"
            :workspace="detail?.workspace || null"
            :order-summary="orderSummary"
            :program="detail?.program || null"
            :acts="acts"
        />
    </div>
</template>

<script setup lang="ts">
import {
    WEDDING_ACT_LABEL,
    WEDDING_CEREMONY_STATUS_LABEL,
    WEDDING_CREW_ROLE_LABEL,
    WEDDING_MEMORIAL_STATUS_LABEL,
    WEDDING_TEMPLATE_VARIABLES
} from '@shared/contracts'
import type {
    WeddingActCode,
    WeddingCeremonyBlockTplDto,
    WeddingCeremonyFlowTplDto,
    WeddingCeremonyProgramDto,
    WeddingCeremonyStatus,
    WeddingCollaboratorItem,
    WeddingCrewRole,
    WeddingDayPlanTplDto,
    WeddingDirectorCue,
    WeddingMemorialStatus,
    WeddingMusicTrackDto,
    WeddingProgramActItem,
    WeddingProgramAudioBlock,
    WeddingProgramSceneItem,
    WeddingTabooAlertItem,
    WeddingVipTitleItem
} from '@shared/contracts'
import { ElMessage, ElMessageBox } from 'element-plus'
import { computed, onMounted, reactive, ref } from 'vue'
import { useRoute } from 'vue-router'
import useClipboard from 'vue-clipboard3'

import { weddingBlockLists, weddingDayPlanLists, weddingFlowLists, weddingTrackLists } from '@/api/wedding-arsenal'
import {
    weddingWorkspaceApplyFlowTemplate,
    weddingWorkspaceDetail,
    weddingWorkspaceGeneratePadCode,
    weddingWorkspaceOrderLists,
    weddingWorkspacePublishMemorial,
    weddingWorkspacePublishProgram,
    weddingWorkspaceSaveAsTemplate,
    weddingWorkspaceSaveMemorialPhotos,
    weddingWorkspaceSaveMeta,
    weddingWorkspaceSaveProgram,
    weddingWorkspaceSyncQuestionnaire
} from '@/api/wedding-workspace'
import type {
    WeddingTeamCandidate,
    WeddingWorkspaceCrewMember,
    WeddingWorkspaceDetailResult,
    WeddingWorkspaceOrderRow,
    WeddingWorkspaceProgramPayload
} from '@/api/wedding-workspace'

import CeremonyPrintSheet from './components/CeremonyPrintSheet.vue'
import MaterialsSpeechTabPanel from './components/MaterialsSpeechTabPanel.vue'
import PhoneRehearsalPreview from './components/PhoneRehearsalPreview.vue'
import TimelineTabPanel from './components/TimelineTabPanel.vue'

interface AudioBlockEditor extends WeddingProgramAudioBlock {
    candidate_track_ids: number[]
}

interface ActEditor {
    act_code: WeddingActCode
    act_title: string
    audio_blocks: AudioBlockEditor[]
}

interface MetaForm {
    groom_name: string
    groom_pinyin: string
    bride_name: string
    bride_pinyin: string
    groom_parents: string
    bride_parents: string
}

const ACT_CODES: WeddingActCode[] = ['act1', 'act2', 'act3', 'act4']

const SCENE_CONFIRM_LABEL: Record<string, string> = {
    pending: '待确认',
    locked: '已确认',
    swapped: '已换歌',
    comment: '已批注'
}

const route = useRoute()
const { toClipboard } = useClipboard()

const loading = ref(false)
const orderSearching = ref(false)
const syncing = ref(false)
const savingMeta = ref(false)
const savingProgram = ref(false)
const applying = ref(false)
const publishing = ref(false)

const orderOptions = ref<WeddingWorkspaceOrderRow[]>([])
const selectedOrderId = ref<number | undefined>(undefined)
const detail = ref<WeddingWorkspaceDetailResult | null>(null)

const flows = ref<WeddingCeremonyFlowTplDto[]>([])
const blocks = ref<WeddingCeremonyBlockTplDto[]>([])
const tracks = ref<WeddingMusicTrackDto[]>([])
const dayPlanTemplates = ref<WeddingDayPlanTplDto[]>([])
const selectedFlowId = ref<number | undefined>(undefined)

const activeTab = ref('program')
const programTitle = ref('')
const acts = ref<ActEditor[]>(buildActs(null))
const printVisible = ref(false)
const publishVisible = ref(false)
const publishToken = ref('')
const publishSharePath = ref('')

const padDialogVisible = ref(false)
const padGenerating = ref(false)
const padCode = ref('')
const padExpireAt = ref(0)
const padTtl = ref(24)
const padWebPath = ref('')
const padWebUrl = computed(() => (padWebPath.value ? `${window.location.origin}${padWebPath.value}` : ''))

const templateDialogVisible = ref(false)
const templateSaving = ref(false)
const templateName = ref('')
const templateStyleTag = ref('')

const memorialDialogVisible = ref(false)
const memorialSaving = ref(false)
const memorialPublishing = ref(false)
const memorialPhotos = ref<string[]>([])
const memorialSharePath = ref('')

const questionnaireOpen = ref<string[]>([])

const metaForm = reactive<MetaForm>({
    groom_name: '',
    groom_pinyin: '',
    bride_name: '',
    bride_pinyin: '',
    groom_parents: '',
    bride_parents: ''
})

const tabooAlerts = ref<WeddingTabooAlertItem[]>([])
const vipTitles = ref<WeddingVipTitleItem[]>([])
const extraCollaborators = ref<WeddingCollaboratorItem[]>([])

const templateVariables = [...WEDDING_TEMPLATE_VARIABLES]

const orderSummary = computed<Record<string, any> | null>(
    () => (detail.value?.order as Record<string, any>) || null
)

const ceremonyStatusText = computed(
    () =>
        WEDDING_CEREMONY_STATUS_LABEL[
            String(detail.value?.workspace?.ceremony_status || 'draft') as WeddingCeremonyStatus
        ] || '草稿'
)

const ceremonyTagType = computed(() => {
    const status = detail.value?.workspace?.ceremony_status
    if (status === 'confirmed') return 'success'
    if (status === 'published') return 'warning'
    return 'info'
})

const memorialStatus = computed<WeddingMemorialStatus>(
    () => (detail.value?.workspace?.memorial_status || 'none') as WeddingMemorialStatus
)

const memorialStatusText = computed(
    () => WEDDING_MEMORIAL_STATUS_LABEL[memorialStatus.value] || '未创建'
)

const memorialTagType = computed(() => {
    if (memorialStatus.value === 'published') return 'success'
    if (memorialStatus.value === 'draft') return 'warning'
    return 'info'
})

const memorialPublishedText = computed(() =>
    formatTime(detail.value?.workspace?.memorial_published_at || 0)
)

const padExpireText = computed(() => formatTime(padExpireAt.value))

function formatTime(timestamp: number) {
    if (!timestamp) return ''
    return new Date(timestamp * 1000).toLocaleString('zh-CN', { hour12: false })
}

const crewMembers = computed<WeddingWorkspaceCrewMember[]>(
    () => detail.value?.role_context?.crew_members || []
)

const teamCandidates = computed<WeddingTeamCandidate[]>(
    () => detail.value?.team_candidates || []
)

const questionnaireAnswers = computed(
    () => detail.value?.questionnaire?.raw_answers || []
)

// ---------------- 数据规范化 ----------------

function buildActs(raw: WeddingProgramActItem[] | null | undefined): ActEditor[] {
    const source = Array.isArray(raw) ? raw : []
    return ACT_CODES.map((code) => {
        const matched = source.find((item) => item.act_code === code)
        return {
            act_code: code,
            act_title: matched?.act_title || WEDDING_ACT_LABEL[code],
            audio_blocks: (matched?.audio_blocks || []).map((block) => ({
                block_title: block.block_title || '',
                track_id: Number(block.track_id) || 0,
                track_title: block.track_title || '',
                audio_url: block.audio_url || '',
                start_sec: Number(block.start_sec) || 0,
                scenes: (block.scenes || []).map((scene) => normalizeScene(scene)),
                candidate_tracks: (block.candidate_tracks || []).map((track) => ({ ...track })),
                candidate_track_ids: (block.candidate_tracks || []).map((track) => track.id)
            }))
        }
    })
}

function normalizeScene(scene: WeddingProgramSceneItem): WeddingProgramSceneItem {
    const cue = (scene.director_cue || {}) as WeddingDirectorCue
    return {
        scene_no: Number(scene.scene_no) || 0,
        title: scene.title || '',
        action_prompt: scene.action_prompt || '',
        cue_sec: Number(scene.cue_sec) || 0,
        cue_button_label: scene.cue_button_label || '',
        mood_image_url: scene.mood_image_url || '',
        mc_design: scene.mc_design || '',
        director_cue: {
            standby_tip: cue.standby_tip || '',
            light_tip: cue.light_tip || '',
            mic_tip: cue.mic_tip || '',
            prop_tags: [...(cue.prop_tags || [])]
        },
        confirm_status: scene.confirm_status || 'pending',
        couple_comment: scene.couple_comment || ''
    }
}

const applyDetail = (result: WeddingWorkspaceDetailResult) => {
    detail.value = result
    const workspace = result.workspace
    metaForm.groom_name = workspace.groom_name || ''
    metaForm.groom_pinyin = workspace.groom_pinyin || ''
    metaForm.bride_name = workspace.bride_name || ''
    metaForm.bride_pinyin = workspace.bride_pinyin || ''
    metaForm.groom_parents = workspace.groom_parents || ''
    metaForm.bride_parents = workspace.bride_parents || ''
    tabooAlerts.value = (workspace.taboo_alerts || []).map((item) => ({ ...item }))
    vipTitles.value = (workspace.vip_titles || []).map((item) => ({ ...item }))
    extraCollaborators.value = (workspace.extra_collaborators || []).map((item) => ({
        ...item
    }))
    programTitle.value = result.program?.title || '仪式流程'
    acts.value = buildActs(result.program?.acts || null)
    ensureOrderOption(result)
}

const ensureOrderOption = (result: WeddingWorkspaceDetailResult) => {
    const order = result.order
    if (!order?.id) return
    if (orderOptions.value.some((row) => row.order_id === order.id)) return
    orderOptions.value.unshift({
        order_id: order.id,
        order_sn: order.order_sn,
        service_date: order.service_date,
        service_address: order.service_address,
        customer_name: order.customer_name,
        contact_mobile: order.contact_mobile,
        order_status: order.order_status,
        order_status_text: order.order_status_text,
        workspace_id: result.workspace.id,
        has_workspace: 1,
        ceremony_status: result.workspace.ceremony_status,
        confirmed_version: result.workspace.confirmed_version,
        memorial_status: result.workspace.memorial_status
    })
}

const updateWorkspace = (workspace: WeddingWorkspaceDetailResult['workspace']) => {
    if (!detail.value) return
    detail.value.workspace = workspace
    const row = orderOptions.value.find((item) => item.order_id === workspace.order_id)
    if (row) {
        row.ceremony_status = workspace.ceremony_status
        row.confirmed_version = workspace.confirmed_version
        row.memorial_status = workspace.memorial_status
        row.workspace_id = workspace.id
        row.has_workspace = 1
    }
}

const applyProgram = (program: WeddingCeremonyProgramDto) => {
    if (!detail.value) return
    detail.value.program = program
    programTitle.value = program.title || '仪式流程'
    acts.value = buildActs(program.acts || null)
}

// ---------------- 订单与详情 ----------------

const orderOptionLabel = (row: WeddingWorkspaceOrderRow) => {
    const customer = row.customer_name || row.contact_mobile || '未命名客户'
    return `${row.order_sn} · ${customer} · ${row.service_date || '待定'}`
}

const loadOrderOptions = async (keyword = '') => {
    orderSearching.value = true
    try {
        const result = await weddingWorkspaceOrderLists({
            keyword: keyword || undefined,
            limit: 50
        })
        orderOptions.value = result.lists || []
    } catch {
        orderOptions.value = []
    } finally {
        orderSearching.value = false
    }
}

const handleOrderSearch = (keyword: string) => {
    void loadOrderOptions(keyword)
}

const handleOrderChange = (value: number | undefined) => {
    if (!value) return
    void loadWorkspace(value)
}

const loadWorkspace = async (orderId: number) => {
    loading.value = true
    try {
        const [detailResult, flowResult, blockResult, trackResult, dayPlanResult] = await Promise.all([
            weddingWorkspaceDetail({ order_id: orderId }),
            weddingFlowLists({ all: 1 }),
            weddingBlockLists({ all: 1 }),
            weddingTrackLists({ all: 1 }),
            weddingDayPlanLists({ all: 1 })
        ])
        selectedOrderId.value = orderId
        flows.value = flowResult.lists || []
        blocks.value = blockResult.lists || []
        tracks.value = trackResult.lists || []
        dayPlanTemplates.value = dayPlanResult.lists || []
        applyDetail(detailResult)
    } catch {
        // 请求层已提示错误
    } finally {
        loading.value = false
    }
}

const refreshWorkspace = async () => {
    if (!selectedOrderId.value) return
    const result = await weddingWorkspaceDetail({ order_id: selectedOrderId.value })
    applyDetail(result)
}

// ---------------- 左栏：主舱信息 ----------------

const addTaboo = () => {
    tabooAlerts.value.push({ title: '', content: '', highlight: true })
}

const addVipTitle = () => {
    vipTitles.value.push({ name: '', title: '', pinyin: '', note: '' })
}

const crewRoleLabel = (role: string) =>
    (WEDDING_CREW_ROLE_LABEL as Record<string, string>)[role] || '主持人'

const isCandidateChecked = (staffId: number) =>
    extraCollaborators.value.some((item) => item.staff_id === staffId)

const candidateRole = (staffId: number): WeddingCrewRole =>
    extraCollaborators.value.find((item) => item.staff_id === staffId)?.role || 'mc'

const toggleCandidate = (member: WeddingTeamCandidate, checked: boolean) => {
    if (checked) {
        if (isCandidateChecked(member.staff_id)) return
        extraCollaborators.value.push({
            role: member.role || 'mc',
            staff_id: member.staff_id,
            name: member.name,
            avatar: member.avatar
        })
        return
    }
    extraCollaborators.value = extraCollaborators.value.filter(
        (item) => item.staff_id !== member.staff_id
    )
}

const updateCollaboratorRole = (staffId: number, role: string) => {
    const target = extraCollaborators.value.find((item) => item.staff_id === staffId)
    if (target) {
        target.role = role as WeddingCrewRole
    }
}

const handleSyncQuestionnaire = async () => {
    if (!selectedOrderId.value) return
    syncing.value = true
    try {
        const result = await weddingWorkspaceSyncQuestionnaire({
            order_id: selectedOrderId.value
        })
        updateWorkspace(result.workspace)
        if (detail.value) {
            detail.value.questionnaire = result.questionnaire
        }
        metaForm.groom_name = result.workspace.groom_name || ''
        metaForm.bride_name = result.workspace.bride_name || ''
        metaForm.groom_parents = result.workspace.groom_parents || ''
        metaForm.bride_parents = result.workspace.bride_parents || ''
        tabooAlerts.value = (result.workspace.taboo_alerts || []).map((item) => ({ ...item }))
        ElMessage.success(
            result.updated_fields.length
                ? `已吸取 ${result.updated_fields.length} 项信息`
                : '暂无新增问卷信息'
        )
    } catch {
        // 请求层已提示错误
    } finally {
        syncing.value = false
    }
}

const handleSaveMeta = async () => {
    if (!selectedOrderId.value) return
    savingMeta.value = true
    try {
        const result = await weddingWorkspaceSaveMeta({
            order_id: selectedOrderId.value,
            ...metaForm,
            vip_titles: vipTitles.value,
            taboo_alerts: tabooAlerts.value,
            extra_collaborators: extraCollaborators.value
        })
        updateWorkspace(result.workspace)
        ElMessage.success('主舱信息已保存')
    } catch {
        // 请求层已提示错误
    } finally {
        savingMeta.value = false
    }
}

// ---------------- 中栏：仪式编排 ----------------

const actLabel = (code: string) => (WEDDING_ACT_LABEL as Record<string, string>)[code] || code

const sceneConfirmLabel = (status: string) => SCENE_CONFIRM_LABEL[status] || status

const blocksForAct = (actCode: string) => blocks.value.filter((block) => block.act_code === actCode)

const findTrack = (trackId: number) => tracks.value.find((track) => track.id === trackId)

const buildCandidateSnapshot = (block: AudioBlockEditor) => {
    const ids = Array.from(
        new Set([block.track_id, ...block.candidate_track_ids].filter((id) => id > 0))
    )
    const snapshot: WeddingMusicTrackDto[] = []
    ids.forEach((id) => {
        const track = findTrack(id)
        if (track) snapshot.push(track)
    })
    return snapshot
}

const syncCandidateSnapshot = (block: AudioBlockEditor) => {
    block.candidate_tracks = buildCandidateSnapshot(block)
}

const changeMainTrack = (actIndex: number, blockIndex: number, value: unknown) => {
    const block = acts.value[actIndex]?.audio_blocks?.[blockIndex]
    if (!block) return
    const trackId = Number(value) || 0
    block.track_id = trackId
    const track = findTrack(trackId)
    block.track_title = track?.title || ''
    block.audio_url = track?.audio_url || ''
    block.start_sec = Number(track?.default_cues?.[0]?.sec) || 0
    if (trackId > 0 && !block.candidate_track_ids.includes(trackId)) {
        block.candidate_track_ids = [...block.candidate_track_ids, trackId]
    }
    syncCandidateSnapshot(block)
}

const updateCandidates = (block: AudioBlockEditor, value: unknown) => {
    const ids = Array.isArray(value) ? value.map((item) => Number(item) || 0) : []
    block.candidate_track_ids = ids.filter((id) => id > 0)
    syncCandidateSnapshot(block)
}

const addAudioBlock = (actIndex: number) => {
    acts.value[actIndex]?.audio_blocks.push({
        block_title: '',
        track_id: 0,
        track_title: '',
        audio_url: '',
        start_sec: 0,
        scenes: [],
        candidate_tracks: [],
        candidate_track_ids: []
    })
}

const removeAudioBlock = (actIndex: number, blockIndex: number) => {
    acts.value[actIndex]?.audio_blocks.splice(blockIndex, 1)
}

const renderVars = (text: string) => {
    const vars: Record<string, string> = {
        '{groom_name}': metaForm.groom_name,
        '{bride_name}': metaForm.bride_name,
        '{groom_parents}': metaForm.groom_parents,
        '{bride_parents}': metaForm.bride_parents,
        '{service_date}': String(orderSummary.value?.service_date || ''),
        '{venue_name}': String(orderSummary.value?.service_address || '')
    }
    return text.replace(
        /\{(groom_name|bride_name|groom_parents|bride_parents|service_date|venue_name)\}/g,
        (match) => vars[match] || ''
    )
}

const nextSceneNo = () => {
    let max = 0
    acts.value.forEach((act) => {
        act.audio_blocks.forEach((block) => {
            block.scenes.forEach((scene) => {
                max = Math.max(max, Number(scene.scene_no) || 0)
            })
        })
    })
    return max + 1
}

const buildSceneFromBlock = (tpl: WeddingCeremonyBlockTplDto, existingCount: number): WeddingProgramSceneItem => {
    const track = tpl.default_track_id ? findTrack(tpl.default_track_id) : undefined
    const cue = track?.default_cues?.[existingCount] || track?.default_cues?.[0]
    return {
        scene_no: nextSceneNo(),
        title: tpl.block_title,
        action_prompt: renderVars(tpl.action_prompt || ''),
        cue_sec: Number(cue?.sec) || 0,
        cue_button_label: cue?.label || '下一环节',
        mood_image_url: tpl.mood_image_url || '',
        mc_design: renderVars(tpl.mc_design_tpl || ''),
        director_cue: {
            standby_tip: tpl.director_cue?.standby_tip || '',
            light_tip: tpl.director_cue?.light_tip || '',
            mic_tip: tpl.director_cue?.mic_tip || '',
            prop_tags: [...(tpl.director_cue?.prop_tags || [])]
        },
        confirm_status: 'pending',
        couple_comment: ''
    }
}

const insertLibraryBlock = (actIndex: number, blockId: number) => {
    const act = acts.value[actIndex]
    const tpl = blocks.value.find((item) => item.id === blockId)
    if (!act || !tpl) return

    let block = act.audio_blocks[act.audio_blocks.length - 1]
    if (!block) {
        block = {
            block_title: '',
            track_id: 0,
            track_title: '',
            audio_url: '',
            start_sec: 0,
            scenes: [],
            candidate_tracks: [],
            candidate_track_ids: []
        }
        act.audio_blocks.push(block)
    }
    if (!block.track_id && tpl.default_track_id) {
        changeMainTrack(actIndex, act.audio_blocks.length - 1, tpl.default_track_id)
    }

    block.scenes.push(buildSceneFromBlock(tpl, block.scenes.length))

    const candidateIds = [...(tpl.candidate_track_ids || [])]
    if (candidateIds.length) {
        const merged = new Set([...block.candidate_track_ids, ...candidateIds])
        block.candidate_track_ids = Array.from(merged).filter((id) => findTrack(id))
        syncCandidateSnapshot(block)
    }
}

const addScene = (block: AudioBlockEditor) => {
    block.scenes.push({
        scene_no: nextSceneNo(),
        title: '',
        action_prompt: '',
        cue_sec: 0,
        cue_button_label: '下一环节',
        mood_image_url: '',
        mc_design: '',
        director_cue: { standby_tip: '', light_tip: '', mic_tip: '', prop_tags: [] },
        confirm_status: 'pending',
        couple_comment: ''
    })
}

const moveScene = (block: AudioBlockEditor, index: number, delta: number) => {
    const target = index + delta
    if (target < 0 || target >= block.scenes.length) return
    const next = [...block.scenes]
    const [moved] = next.splice(index, 1)
    next.splice(target, 0, moved)
    block.scenes = next
}

const appendVariable = (scene: WeddingProgramSceneItem, variable: string) => {
    scene.mc_design = `${scene.mc_design}${variable}`
}

const serializeActs = () =>
    acts.value.map((act) => ({
        act_code: act.act_code,
        act_title: act.act_title,
        audio_blocks: act.audio_blocks.map((block) => ({
            block_title: block.block_title || '',
            track_id: block.track_id,
            track_title: block.track_title,
            audio_url: block.audio_url,
            start_sec: block.start_sec,
            candidate_tracks: buildCandidateSnapshot(block),
            scenes: block.scenes.map((scene) => ({
                ...scene,
                director_cue: {
                    standby_tip: scene.director_cue?.standby_tip || '',
                    light_tip: scene.director_cue?.light_tip || '',
                    mic_tip: scene.director_cue?.mic_tip || '',
                    prop_tags: [...(scene.director_cue?.prop_tags || [])]
                }
            }))
        }))
    }))

const buildProgramPayload = (): WeddingWorkspaceProgramPayload => ({
    order_id: Number(selectedOrderId.value) || 0,
    title: programTitle.value || '仪式流程',
    acts: serializeActs()
})

const requestSaveProgram = async () => {
    const result = await weddingWorkspaceSaveProgram(buildProgramPayload())
    if (detail.value) {
        detail.value.program_versions = result.program_versions || detail.value.program_versions
    }
    updateWorkspace(result.workspace)
    applyProgram(result.program)
    return result
}

const handleSaveProgram = async () => {
    if (!selectedOrderId.value) return
    savingProgram.value = true
    try {
        await requestSaveProgram()
        ElMessage.success('仪式流程已保存')
    } catch {
        // 请求层已提示错误
    } finally {
        savingProgram.value = false
    }
}

// ---------------- 顶部操作 ----------------

const handleApplyFlow = async () => {
    if (!selectedOrderId.value || !selectedFlowId.value) return
    try {
        await ElMessageBox.confirm('套用母版将覆盖当前编排草稿，确认继续？', '60 秒套用母版', {
            type: 'warning'
        })
    } catch {
        return
    }
    applying.value = true
    try {
        const result = await weddingWorkspaceApplyFlowTemplate({
            order_id: selectedOrderId.value,
            flow_tpl_id: selectedFlowId.value
        })
        if (detail.value) {
            detail.value.program_versions = result.program_versions || detail.value.program_versions
        }
        updateWorkspace(result.workspace)
        applyProgram(result.program)
        ElMessage.success('母版已套用')
    } catch {
        // 请求层已提示错误
    } finally {
        applying.value = false
    }
}

const handlePublish = async () => {
    if (!selectedOrderId.value) return
    publishing.value = true
    try {
        await requestSaveProgram()
        const result = await weddingWorkspacePublishProgram({
            order_id: selectedOrderId.value
        })
        updateWorkspace(result.workspace)
        if (detail.value) {
            detail.value.program = result.program
        }
        publishToken.value = result.workspace.couple_share_token
        publishSharePath.value = result.share_path
        publishVisible.value = true
        ElMessage.success('已发布给新人')
    } catch {
        // 请求层已提示错误
    } finally {
        publishing.value = false
    }
}

const copyText = async (text: string, message: string) => {
    if (!text) return
    try {
        await toClipboard(text)
        ElMessage.success(message)
    } catch {
        ElMessage.warning('复制失败，请手动选择')
    }
}

// ---------------- 场控音控码 / 反存母版 / 声音纪念卡 ----------------

const openPadDialog = () => {
    const workspace = detail.value?.workspace
    padCode.value = workspace?.pad_console_code || ''
    padExpireAt.value = workspace?.pad_console_expire_at || 0
    padWebPath.value = padCode.value ? `/pc/wedding-soundpad?code=${padCode.value}` : ''
    padTtl.value = 24
    padDialogVisible.value = true
}

const handleGeneratePadCode = async () => {
    if (!selectedOrderId.value) return
    padGenerating.value = true
    try {
        const result = await weddingWorkspaceGeneratePadCode({
            order_id: selectedOrderId.value,
            ttl_hours: padTtl.value
        })
        padCode.value = result.pad_console_code
        padExpireAt.value = result.pad_console_expire_at
        padWebPath.value = result.web_path || `/pc/wedding-soundpad?code=${result.pad_console_code}`
        if (detail.value) {
            detail.value.workspace.pad_console_code = result.pad_console_code
            detail.value.workspace.pad_console_expire_at = result.pad_console_expire_at
        }
        ElMessage.success('场控口令已生成')
    } catch {
        // 请求层已提示错误
    } finally {
        padGenerating.value = false
    }
}

const openSoundpad = () => {
    if (!padCode.value) return
    const path = padWebPath.value || `/pc/wedding-soundpad?code=${padCode.value}`
    window.open(`${window.location.origin}${path}`, '_blank')
}

const openTemplateDialog = () => {
    templateName.value = `${programTitle.value || '仪式流程'} · 高光母版`
    templateStyleTag.value = ''
    templateDialogVisible.value = true
}

const handleSaveAsTemplate = async () => {
    if (!selectedOrderId.value || !templateName.value.trim()) return
    templateSaving.value = true
    try {
        await weddingWorkspaceSaveAsTemplate({
            order_id: selectedOrderId.value,
            tpl_name: templateName.value.trim(),
            style_tag: templateStyleTag.value.trim()
        })
        templateDialogVisible.value = false
        ElMessage.success('已反存为个人母版')
        const flowResult = await weddingFlowLists({ all: 1 })
        flows.value = flowResult.lists || []
    } catch {
        // 请求层已提示错误
    } finally {
        templateSaving.value = false
    }
}

const openMemorialDialog = () => {
    memorialPhotos.value = [...(detail.value?.workspace?.memorial_photos || [])]
    memorialSharePath.value = ''
    memorialDialogVisible.value = true
}

const handleSaveMemorialPhotos = async () => {
    if (!selectedOrderId.value) return
    memorialSaving.value = true
    try {
        const result = await weddingWorkspaceSaveMemorialPhotos({
            order_id: selectedOrderId.value,
            photos: memorialPhotos.value
        })
        updateWorkspace(result.workspace)
        ElMessage.success('纪念卡美照已保存')
    } catch {
        // 请求层已提示错误
    } finally {
        memorialSaving.value = false
    }
}

const handlePublishMemorial = async () => {
    if (!selectedOrderId.value) return
    memorialPublishing.value = true
    try {
        if (memorialPhotos.value.length) {
            const saved = await weddingWorkspaceSaveMemorialPhotos({
                order_id: selectedOrderId.value,
                photos: memorialPhotos.value
            })
            updateWorkspace(saved.workspace)
        }
        const result = await weddingWorkspacePublishMemorial({
            order_id: selectedOrderId.value
        })
        updateWorkspace(result.workspace)
        memorialSharePath.value = result.share_path
        ElMessage.success('声音纪念卡已点亮发给新人')
    } catch {
        // 请求层已提示错误
    } finally {
        memorialPublishing.value = false
    }
}

onMounted(async () => {
    const queryOrderId = Number(route.query.order_id || 0)
    await loadOrderOptions()
    if (queryOrderId > 0) {
        await loadWorkspace(queryOrderId)
        return
    }
    if (orderOptions.value.length) {
        await loadWorkspace(orderOptions.value[0].order_id)
    }
})
</script>

<style scoped lang="scss">
.workspace {
    display: flex;
    flex-direction: column;
    gap: 12px;
}

.workspace__bar {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    align-items: center;
    justify-content: space-between;
}

.workspace__selector,
.workspace__actions {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
}

.workspace__order-select {
    width: 320px;
}

.workspace__flow-select {
    width: 230px;
}

.workspace__badges {
    display: flex;
    gap: 6px;
    align-items: center;
}

.workspace__grid {
    display: grid;
    grid-template-columns: 340px minmax(0, 1fr) 360px;
    gap: 14px;
    align-items: start;
}

.workspace__preview {
    position: sticky;
    top: 12px;
    width: 100%;
    max-width: 360px;
}

.panel {
    border: 1px solid var(--el-border-color-lighter);
}

.panel__header {
    display: flex;
    gap: 10px;
    align-items: center;
    justify-content: space-between;
}

.panel__title {
    font-size: 14px;
    font-weight: 600;
}

.panel__save {
    width: 100%;
    margin-top: 14px;
}

.meta-form__row {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 8px;
}

.meta-form :deep(.el-form-item) {
    margin-bottom: 10px;
}

.qa-row {
    padding: 6px 0;
    border-bottom: 1px dashed var(--el-border-color-lighter);
}

.qa-row__head {
    display: flex;
    gap: 6px;
    align-items: center;
}

.qa-row__cat {
    flex: none;
    padding: 0 6px;
    font-size: 11px;
    color: var(--el-text-color-secondary);
    background: var(--el-fill-color-light);
    border-radius: 4px;
}

.qa-row__title {
    font-size: 12px;
    font-weight: 500;
}

.qa-row__answer {
    margin-top: 2px;
    font-size: 12px;
    line-height: 1.6;
    color: var(--el-text-color-regular);
}

.section {
    margin-top: 14px;
}

.section__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 6px;
}

.section__title {
    font-size: 13px;
    font-weight: 600;
}

.section__empty {
    padding: 8px;
    font-size: 12px;
    color: var(--el-text-color-placeholder);
    text-align: center;
    background: var(--el-fill-color-lighter);
    border-radius: 6px;
}

.taboo-card {
    padding: 8px;
    margin-bottom: 8px;
    background: #fdf1f0;
    border: 1px solid #f0c2bd;
    border-left: 3px solid #d9534f;
    border-radius: 6px;
}

.taboo-card__head {
    display: flex;
    gap: 6px;
    align-items: center;
    margin-bottom: 6px;
}

.taboo-card :deep(.el-input__wrapper),
.taboo-card :deep(.el-textarea__inner) {
    background: #fff;
}

.vip-row {
    display: flex;
    gap: 6px;
    align-items: flex-start;
    margin-bottom: 8px;
}

.vip-row__inputs {
    display: grid;
    flex: 1;
    grid-template-columns: 1fr 1fr;
    gap: 6px;
}

.crew-list {
    display: flex;
    flex-direction: column;
    gap: 6px;
}

.crew-row {
    display: flex;
    gap: 8px;
    align-items: center;
    padding: 6px 8px;
    font-size: 12px;
    background: var(--el-fill-color-lighter);
    border-radius: 6px;
}

.crew-row__name {
    flex: 1;
    font-weight: 500;
}

.crew-row__badge {
    font-size: 11px;
    color: var(--el-text-color-placeholder);
}

.candidate-list {
    margin-top: 8px;
    padding-top: 8px;
    border-top: 1px dashed var(--el-border-color-lighter);
}

.candidate-row {
    display: flex;
    gap: 8px;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 6px;
}

.candidate-row__role {
    width: 96px;
}

.program-title {
    width: 220px;
}

.program-tabs :deep(.el-tabs__header) {
    margin-bottom: 10px;
}

.act {
    padding: 10px;
    margin-bottom: 12px;
    background: var(--el-fill-color-lighter);
    border-radius: 8px;
}

.act__head {
    display: flex;
    gap: 8px;
    align-items: center;
    margin-bottom: 8px;
}

.act__title {
    width: 180px;
}

.act__insert {
    width: 180px;
}

.act__empty {
    padding: 10px;
    font-size: 12px;
    color: var(--el-text-color-placeholder);
    text-align: center;
    background: var(--el-bg-color);
    border: 1px dashed var(--el-border-color);
    border-radius: 6px;
}

.block {
    padding: 8px;
    margin-top: 8px;
    background: var(--el-bg-color);
    border: 1px solid var(--el-border-color-lighter);
    border-radius: 6px;
}

.block__head {
    display: flex;
    gap: 8px;
    align-items: center;
    margin-bottom: 8px;
}

.block__track {
    width: 180px;
}

.block__candidates {
    flex: 1;
}

.block__scenes {
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.scene-editor {
    display: flex;
    flex-direction: column;
    gap: 6px;
    padding: 8px;
    background: var(--el-fill-color-lighter);
    border: 1px solid transparent;
    border-radius: 6px;
}

.scene-editor.is-flagged {
    background: #fdf6e7;
    border-color: #e8cf9b;
}

.scene-editor__head {
    display: flex;
    gap: 6px;
    align-items: center;
}

.scene-editor__no {
    display: inline-flex;
    flex: none;
    align-items: center;
    justify-content: center;
    width: 22px;
    height: 22px;
    font-size: 11px;
    color: var(--el-color-primary);
    background: var(--el-color-primary-light-9);
    border-radius: 50%;
}

.scene-editor__title {
    flex: 1;
}

.scene-editor__comment {
    padding: 4px 8px;
    font-size: 12px;
    color: #9a6a12;
    background: #fbeccb;
    border-radius: 4px;
}

.scene-editor__confirm {
    font-size: 12px;
    color: var(--el-text-color-secondary);
}

.scene-editor__cue {
    display: grid;
    grid-template-columns: 96px 1fr;
    gap: 6px;
}

.scene-editor__sec {
    width: 100%;
}

.scene-editor__mc {
    display: flex;
    flex-direction: column;
    gap: 4px;
}

.scene-editor__vars {
    width: 120px;
    align-self: flex-end;
}

.scene-editor__director {
    display: grid;
    grid-template-columns: 1fr 1fr 1fr 1.4fr;
    gap: 6px;
}

.publish-panel {
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.publish-panel__label {
    font-size: 12px;
    color: var(--el-text-color-secondary);
}

.publish-panel__row {
    display: flex;
    gap: 8px;
    align-items: center;
}

.publish-panel__code {
    flex: 1;
    padding: 8px 10px;
    font-size: 12px;
    word-break: break-all;
    background: var(--el-fill-color-light);
    border-radius: 6px;
}

.pad-panel {
    display: flex;
    flex-direction: column;
    gap: 12px;
}

.pad-panel__code {
    font-family: 'SFMono-Regular', 'JetBrains Mono', Consolas, 'Courier New', monospace;
    font-size: 34px;
    font-weight: 700;
    letter-spacing: 0.14em;
    text-align: center;
    white-space: nowrap;
    color: #b8914f;
}

.pad-panel__meta {
    font-size: 12px;
    color: var(--el-text-color-secondary);
    text-align: center;
}

.pad-panel__row {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
    justify-content: center;
}

.pad-panel__link {
    display: flex;
    justify-content: center;
}

.pad-panel__path {
    width: 100%;
    padding: 8px 10px;
    overflow-wrap: anywhere;
    font-size: 11px;
    color: var(--el-text-color-secondary);
    text-align: center;
    background: var(--el-fill-color-light);
    border-radius: 6px;
}

.memorial-panel {
    display: flex;
    flex-direction: column;
    gap: 12px;
}

.memorial-panel__status {
    display: flex;
    gap: 8px;
    align-items: center;
}

.memorial-panel__time {
    font-size: 12px;
    color: var(--el-text-color-secondary);
}

.memorial-panel__hint {
    font-size: 12px;
    color: var(--el-text-color-secondary);
}

.memorial-panel__actions {
    display: flex;
    gap: 8px;
    align-items: center;
}

@media (max-width: 1440px) {
    .workspace__grid {
        grid-template-columns: 320px minmax(0, 1fr);
    }

    .workspace__preview {
        position: static;
        grid-column: 1 / -1;
        max-width: 400px;
        margin: 0 auto;
    }
}

@media (max-width: 1100px) {
    .workspace__grid {
        grid-template-columns: 1fr;
    }

    .workspace__preview {
        grid-column: auto;
    }
}
</style>
