<template>
    <div class="arsenal">
        <div class="arsenal__header">
            <div class="arsenal__stats">
                <div
                    v-for="item in statCards"
                    :key="item.tab"
                    class="arsenal__stat"
                    :class="{ 'is-active': activeTab === item.tab }"
                    @click="activeTab = item.tab"
                >
                    <span class="arsenal__stat-label">{{ item.label }}</span>
                    <strong class="arsenal__stat-value">{{ item.total }}</strong>
                    <span class="arsenal__stat-hint">{{ item.hint }}</span>
                </div>
            </div>
            <div class="arsenal__actions">
                <el-input
                    v-model="keyword"
                    clearable
                    placeholder="搜索曲名 / 积木 / 母版 / 标签"
                    class="arsenal__search"
                />
                <el-select
                    v-if="mode === 'staff'"
                    v-model="trackScope"
                    class="arsenal__scope"
                    @change="loadTracks"
                >
                    <el-option label="全部可用" value="all" />
                    <el-option label="门店公共库" value="platform" />
                    <el-option label="我的私有库" value="staff" />
                </el-select>
                <el-button
                    v-else
                    type="primary"
                    :loading="importing"
                    @click="handleImportDefaults"
                >
                    导入内置公共母版
                </el-button>
            </div>
        </div>

        <el-card shadow="never" class="arsenal__body">
            <el-tabs v-model="activeTab">
                <el-tab-pane label="配乐曲库" name="tracks">
                    <div class="filter-line">
                        <el-select
                            v-model="trackTagFilter"
                            clearable
                            filterable
                            placeholder="按情绪 / 场景标签筛选"
                            class="arsenal__tag-filter"
                        >
                            <el-option
                                v-for="tag in allTrackTags"
                                :key="tag"
                                :label="tag"
                                :value="tag"
                            />
                        </el-select>
                        <el-button type="primary" @click="openTrackDialog()">+ 新增曲目</el-button>
                    </div>
                    <el-table v-loading="trackLoading" :data="filteredTracks" row-key="id">
                        <el-table-column label="曲名" min-width="220">
                            <template #default="{ row }">
                                <div class="cell-title">{{ row.title }}</div>
                                <div v-if="row.subtitle" class="cell-sub">{{ row.subtitle }}</div>
                            </template>
                        </el-table-column>
                        <el-table-column label="来源" width="108">
                            <template #default="{ row }">
                                <el-tag :type="row.owner_type === 'platform' ? 'success' : 'info'">
                                    {{ row.owner_type === 'platform' ? '门店公共' : '我的私有' }}
                                </el-tag>
                            </template>
                        </el-table-column>
                        <el-table-column label="时长" width="84">
                            <template #default="{ row }">{{ formatSec(row.duration_sec) }}</template>
                        </el-table-column>
                        <el-table-column label="Cue 点（点击直跳试听）" min-width="220">
                            <template #default="{ row }">
                                <div v-if="row.default_cues?.length" class="chip-line">
                                    <button
                                        v-for="(cue, index) in row.default_cues.slice(0, 4)"
                                        :key="index"
                                        type="button"
                                        class="mini-chip mini-chip--btn"
                                        @click="auditionTrack(row, cue.sec, cue.label)"
                                    >
                                        {{ formatSec(cue.sec) }} {{ cue.label }}
                                    </button>
                                </div>
                                <span v-else class="cell-sub">未打点</span>
                            </template>
                        </el-table-column>
                        <el-table-column label="标签" min-width="140">
                            <template #default="{ row }">
                                <div class="chip-line">
                                    <el-tag
                                        v-for="tag in row.scene_tags"
                                        :key="tag"
                                        size="small"
                                        effect="plain"
                                    >
                                        {{ tag }}
                                    </el-tag>
                                </div>
                            </template>
                        </el-table-column>
                        <el-table-column label="试听" width="110">
                            <template #default="{ row }">
                                <el-button
                                    v-if="row.audio_url"
                                    size="small"
                                    :type="previewTrack?.id === row.id && previewPlaying ? 'warning' : 'primary'"
                                    plain
                                    @click="auditionTrack(row, row.default_cues?.[0]?.sec || 0, row.default_cues?.[0]?.label || '')"
                                >
                                    {{ previewTrack?.id === row.id && previewPlaying ? '播放中' : '试听' }}
                                </el-button>
                                <span v-else class="cell-sub">无音频</span>
                            </template>
                        </el-table-column>
                        <el-table-column label="操作" width="180" fixed="right">
                            <template #default="{ row }">
                                <el-button
                                    v-if="canEditTrack(row)"
                                    link
                                    type="primary"
                                    @click="openTrackDialog(row)"
                                >
                                    编辑
                                </el-button>
                                <el-button
                                    v-if="canEditTrack(row)"
                                    link
                                    type="danger"
                                    @click="handleDelete('track', row)"
                                >
                                    删除
                                </el-button>
                                <el-button
                                    v-if="mode === 'staff' && row.owner_type === 'platform'"
                                    link
                                    @click="handleCloneTrack(row)"
                                >
                                    复制到我的库
                                </el-button>
                            </template>
                        </el-table-column>
                    </el-table>
                    <el-button class="add-btn" type="primary" plain @click="openTrackDialog()">
                        新增曲目
                    </el-button>
                </el-tab-pane>

                <el-tab-pane label="仪式环节积木" name="blocks">
                    <div class="filter-line">
                        <el-radio-group v-model="blockActFilter" @change="loadBlocks">
                            <el-radio-button label="">全部幕次</el-radio-button>
                            <el-radio-button
                                v-for="item in actOptions"
                                :key="item.value"
                                :label="item.value"
                            >
                                {{ item.label }}
                            </el-radio-button>
                        </el-radio-group>
                    </div>
                    <el-table v-loading="blockLoading" :data="filteredBlocks" row-key="id">
                        <el-table-column label="幕次" width="90">
                            <template #default="{ row }">
                                <el-tag effect="plain">{{ actLabel(row.act_code) }}</el-tag>
                            </template>
                        </el-table-column>
                        <el-table-column label="环节" min-width="240">
                            <template #default="{ row }">
                                <div class="cell-title">{{ row.block_title }}</div>
                                <div v-if="row.action_prompt" class="cell-sub">
                                    {{ row.action_prompt }}
                                </div>
                            </template>
                        </el-table-column>
                        <el-table-column label="默认配乐" min-width="160">
                            <template #default="{ row }">
                                {{ trackTitle(row.default_track_id) }}
                            </template>
                        </el-table-column>
                        <el-table-column label="督导要点" min-width="220">
                            <template #default="{ row }">
                                <div class="chip-line">
                                    <el-tag
                                        v-for="tip in blockTips(row.director_cue)"
                                        :key="tip"
                                        size="small"
                                        effect="plain"
                                    >
                                        {{ tip }}
                                    </el-tag>
                                </div>
                            </template>
                        </el-table-column>
                        <el-table-column label="操作" width="130" fixed="right">
                            <template #default="{ row }">
                                <el-button
                                    v-if="canEditBlock(row)"
                                    link
                                    type="primary"
                                    @click="openBlockDialog(row)"
                                >
                                    编辑
                                </el-button>
                                <el-button
                                    v-if="canEditBlock(row)"
                                    link
                                    type="danger"
                                    @click="handleDelete('block', row)"
                                >
                                    删除
                                </el-button>
                            </template>
                        </el-table-column>
                    </el-table>
                    <el-button class="add-btn" type="primary" plain @click="openBlockDialog()">
                        新增环节积木
                    </el-button>
                </el-tab-pane>

                <el-tab-pane label="整场仪式组合母版" name="flows">
                    <el-table v-loading="flowLoading" :data="filteredFlows" row-key="id">
                        <el-table-column label="母版名称" min-width="220">
                            <template #default="{ row }">
                                <div class="cell-title">
                                    {{ row.tpl_name }}
                                    <el-tag v-if="row.is_default === 1" size="small" type="success">
                                        默认
                                    </el-tag>
                                </div>
                                <div v-if="row.style_tag" class="cell-sub">{{ row.style_tag }}</div>
                            </template>
                        </el-table-column>
                        <el-table-column label="幕次" width="90">
                            <template #default="{ row }">
                                {{ flowActs(row.acts_schema).length }} 幕
                            </template>
                        </el-table-column>
                        <el-table-column label="音频块摘要" min-width="280">
                            <template #default="{ row }">
                                <div class="chip-line">
                                    <span
                                        v-for="(act, index) in flowActs(row.acts_schema)"
                                        :key="index"
                                        class="mini-chip"
                                    >
                                        {{ actLabel(act.act_code) }} · {{ (act.audio_blocks || []).length }}
                                        块
                                    </span>
                                </div>
                            </template>
                        </el-table-column>
                        <el-table-column label="操作" width="130" fixed="right">
                            <template #default="{ row }">
                                <el-button
                                    v-if="canEditOwned(row)"
                                    link
                                    type="primary"
                                    @click="openFlowDialog(row)"
                                >
                                    编辑
                                </el-button>
                                <el-button
                                    v-if="canEditOwned(row)"
                                    link
                                    type="danger"
                                    @click="handleDelete('flow', row)"
                                >
                                    删除
                                </el-button>
                            </template>
                        </el-table-column>
                    </el-table>
                    <el-button class="add-btn" type="primary" plain @click="openFlowDialog()">
                        新增整场母版
                    </el-button>
                </el-tab-pane>

                <el-tab-pane label="管家全天 / 婚品 / 致辞" name="dayPlans">
                    <div class="filter-line">
                        <el-radio-group v-model="dayPlanTypeFilter" @change="loadDayPlans">
                            <el-radio-button label="">全部</el-radio-button>
                            <el-radio-button
                                v-for="item in dayPlanTypeOptions"
                                :key="item.value"
                                :label="item.value"
                            >
                                {{ item.label }}
                            </el-radio-button>
                        </el-radio-group>
                    </div>
                    <el-table v-loading="dayPlanLoading" :data="dayPlans" row-key="id">
                        <el-table-column label="母版名称" min-width="220">
                            <template #default="{ row }">
                                <div class="cell-title">{{ row.tpl_name }}</div>
                                <div class="cell-sub">
                                    {{ dayPlanTypeLabel(row.tpl_type) }} ·
                                    {{ moduleLabel(row.module_key) }}
                                </div>
                            </template>
                        </el-table-column>
                        <el-table-column label="内容摘要" min-width="320">
                            <template #default="{ row }">{{ dayPlanSummary(row) }}</template>
                        </el-table-column>
                        <el-table-column label="操作" width="130" fixed="right">
                            <template #default="{ row }">
                                <el-button
                                    v-if="canEditOwned(row)"
                                    link
                                    type="primary"
                                    @click="openDayPlanDialog(row)"
                                >
                                    编辑
                                </el-button>
                                <el-button
                                    v-if="canEditOwned(row)"
                                    link
                                    type="danger"
                                    @click="handleDelete('day_plan', row)"
                                >
                                    删除
                                </el-button>
                            </template>
                        </el-table-column>
                    </el-table>
                    <el-button class="add-btn" type="primary" plain @click="openDayPlanDialog()">
                        新增管家母版
                    </el-button>
                </el-tab-pane>
            </el-tabs>
        </el-card>

        <GlobalAudioPreviewBar
            :track="previewTrack"
            :cue-sec="previewCueSec"
            :cue-label="previewCueLabel"
            :play-seq="previewPlaySeq"
            @close="previewTrack = null"
            @state-change="({ playing }) => (previewPlaying = playing)"
        />

        <el-dialog
            v-model="trackDialogVisible"
            :title="trackForm.id ? '编辑曲目' : '新增曲目'"
            width="820px"
            destroy-on-close
        >
            <el-form label-width="92px">
                <el-form-item label="曲目名称" required>
                    <el-input v-model="trackForm.title" placeholder="曲目名称" />
                </el-form-item>
                <el-form-item label="副标题">
                    <el-input v-model="trackForm.subtitle" placeholder="适用场景或版本说明" />
                </el-form-item>
                <el-form-item label="音频与波形">
                    <WaveformCueEditor
                        v-model:audio-url="trackForm.audio_url"
                        v-model:audio-file-id="trackForm.audio_file_id"
                        v-model:duration-sec="trackForm.duration_sec"
                        v-model:waveform-peaks="trackForm.waveform_peaks"
                        v-model:waveform-status="trackForm.waveform_status"
                        v-model:cues="trackForm.default_cues"
                        :upload-scope="mode === 'staff' ? 'mine' : 'public'"
                        @parsing-change="handleTrackWaveformState"
                    />
                </el-form-item>
                <el-form-item label="封面图">
                    <material-picker v-model="trackForm.mood_image_url" :limit="1" />
                </el-form-item>
                <el-form-item label="场景标签">
                    <el-select
                        v-model="trackForm.scene_tags"
                        multiple
                        filterable
                        allow-create
                        default-first-option
                        placeholder="回车创建标签"
                    />
                </el-form-item>
                <el-form-item label="排序">
                    <el-input-number v-model="trackForm.sort" :min="0" :max="9999" />
                </el-form-item>
                <el-form-item label="启用">
                    <el-switch
                        v-model="trackForm.status"
                        :active-value="1"
                        :inactive-value="0"
                    />
                </el-form-item>
            </el-form>
            <template #footer>
                <el-button @click="trackDialogVisible = false">取消</el-button>
                <el-button
                    type="primary"
                    :loading="saving"
                    :disabled="trackWaveformState.blocking"
                    @click="saveTrack"
                >
                    {{
                        trackWaveformState.status === 'parsing'
                            ? '波形解析中…'
                            : trackWaveformState.status === 'error'
                              ? '请处理波形'
                              : '保存'
                    }}
                </el-button>
            </template>
        </el-dialog>

        <el-dialog
            v-model="blockDialogVisible"
            :title="blockForm.id ? '编辑环节积木' : '新增环节积木'"
            width="760px"
            destroy-on-close
        >
            <el-form label-width="96px">
                <el-form-item label="幕次" required>
                    <el-select v-model="blockForm.act_code">
                        <el-option
                            v-for="item in actOptions"
                            :key="item.value"
                            :label="item.label"
                            :value="item.value"
                        />
                    </el-select>
                </el-form-item>
                <el-form-item label="环节标题" required>
                    <el-input v-model="blockForm.block_title" placeholder="如：新郎登场" />
                </el-form-item>
                <el-form-item label="动作提示">
                    <el-input
                        v-model="blockForm.action_prompt"
                        type="textarea"
                        :rows="2"
                        placeholder="现场动作与走位提示"
                    />
                </el-form-item>
                <el-form-item label="主持文案">
                    <div class="mc-editor">
                        <div class="chip-line">
                            <el-button
                                v-for="variable in templateVariables"
                                :key="variable.key"
                                size="small"
                                plain
                                @click="appendTemplateVariable(variable.key)"
                            >
                                {{ variable.label }}
                            </el-button>
                        </div>
                        <el-input
                            v-model="blockForm.mc_design_tpl"
                            type="textarea"
                            :rows="4"
                            placeholder="支持 {groom_name} 等变量"
                        />
                    </div>
                </el-form-item>
                <el-form-item label="默认配乐">
                    <el-select v-model="blockForm.default_track_id" clearable filterable>
                        <el-option
                            v-for="track in tracks"
                            :key="track.id"
                            :label="track.title"
                            :value="track.id"
                        />
                    </el-select>
                </el-form-item>
                <el-form-item label="备选曲目">
                    <el-select
                        v-model="blockForm.candidate_track_ids"
                        multiple
                        filterable
                        :multiple-limit="5"
                        placeholder="最多 5 首"
                    >
                        <el-option
                            v-for="track in tracks"
                            :key="track.id"
                            :label="track.title"
                            :value="track.id"
                        />
                    </el-select>
                </el-form-item>
                <el-form-item label="候场指令">
                    <el-input v-model="blockForm.director_cue.standby_tip" placeholder="候场提示" />
                </el-form-item>
                <el-form-item label="灯光指令">
                    <el-input v-model="blockForm.director_cue.light_tip" placeholder="灯光提示" />
                </el-form-item>
                <el-form-item label="麦克风">
                    <el-input v-model="blockForm.director_cue.mic_tip" placeholder="麦克风提示" />
                </el-form-item>
                <el-form-item label="道具标签">
                    <el-select
                        v-model="blockForm.director_cue.prop_tags"
                        multiple
                        filterable
                        allow-create
                        default-first-option
                        placeholder="回车创建道具标签"
                    />
                </el-form-item>
                <el-form-item label="联动婚品">
                    <el-select
                        v-model="blockForm.linked_material_keys"
                        multiple
                        filterable
                        allow-create
                        default-first-option
                        placeholder="回车创建婚品关键词"
                    />
                </el-form-item>
                <el-form-item label="排序">
                    <el-input-number v-model="blockForm.sort" :min="0" :max="9999" />
                </el-form-item>
                <el-form-item label="启用">
                    <el-switch
                        v-model="blockForm.status"
                        :active-value="1"
                        :inactive-value="0"
                    />
                </el-form-item>
            </el-form>
            <template #footer>
                <el-button @click="blockDialogVisible = false">取消</el-button>
                <el-button type="primary" :loading="saving" @click="saveBlock">保存</el-button>
            </template>
        </el-dialog>

        <el-dialog
            v-model="flowDialogVisible"
            :title="flowForm.id ? '编辑整场母版' : '新增整场母版'"
            width="920px"
            destroy-on-close
        >
            <el-form label-width="92px">
                <el-form-item label="母版名称" required>
                    <el-input v-model="flowForm.tpl_name" placeholder="如：暗场浪漫仪式标准版" />
                </el-form-item>
                <el-form-item label="风格标签">
                    <el-input v-model="flowForm.style_tag" placeholder="如：暗场浪漫 / 草坪轻奢" />
                </el-form-item>
                <el-form-item label="默认母版">
                    <el-switch v-model="flowForm.is_default" :active-value="1" :inactive-value="0" />
                </el-form-item>
            </el-form>

            <FlowSchemaBuilder
                v-model="flowForm.acts_schema"
                :tracks="tracks"
                :blocks="blocks"
                @audition="auditionTrack"
            />

            <template #footer>
                <el-button @click="flowDialogVisible = false">取消</el-button>
                <el-button type="primary" :loading="saving" @click="saveFlow">保存</el-button>
            </template>
        </el-dialog>

        <el-dialog
            v-model="dayPlanDialogVisible"
            :title="dayPlanForm.id ? '编辑管家母版' : '新增管家母版'"
            width="820px"
            destroy-on-close
        >
            <el-form label-width="92px">
                <el-form-item label="母版类型" required>
                    <el-select v-model="dayPlanForm.tpl_type">
                        <el-option
                            v-for="item in dayPlanTypeOptions"
                            :key="item.value"
                            :label="item.label"
                            :value="item.value"
                        />
                    </el-select>
                </el-form-item>
                <el-form-item label="模块键">
                    <el-select
                        v-model="dayPlanForm.module_key"
                        filterable
                        allow-create
                        default-first-option
                        placeholder="选择或创建模块键"
                    >
                        <el-option
                            v-for="item in moduleKeyOptions"
                            :key="item.value"
                            :label="item.label"
                            :value="item.value"
                        />
                    </el-select>
                </el-form-item>
                <el-form-item label="母版名称" required>
                    <el-input v-model="dayPlanForm.tpl_name" placeholder="母版名称" />
                </el-form-item>
            </el-form>

            <template v-if="dayPlanForm.tpl_type === 'timeline_module'">
                <div class="section-head">
                    <span>时间轴节点</span>
                    <el-button link type="primary" @click="addTimelineNode">添加节点</el-button>
                </div>
                <div v-for="(node, index) in dayPlanForm.nodes" :key="index" class="day-row">
                    <el-input v-model="node.base_time" placeholder="06:30" class="day-row__time" />
                    <el-input v-model="node.title" placeholder="事项" />
                    <el-input v-model="node.location_name" placeholder="地点" />
                    <el-select
                        v-model="node.visible_roles"
                        multiple
                        collapse-tags
                        placeholder="可见角色"
                        class="day-row__roles"
                    >
                        <el-option
                            v-for="role in timelineRoleOptions"
                            :key="role.value"
                            :label="role.label"
                            :value="role.value"
                        />
                    </el-select>
                    <el-input v-model="node.role_tips_text" placeholder="角色提示" />
                    <el-button link type="danger" @click="dayPlanForm.nodes.splice(index, 1)">
                        删除
                    </el-button>
                </div>
            </template>

            <template v-if="dayPlanForm.tpl_type === 'material_pack'">
                <div class="section-head">
                    <span>婚品清单</span>
                    <el-button link type="primary" @click="addMaterialItem">添加婚品</el-button>
                </div>
                <div v-for="(item, index) in dayPlanForm.materials" :key="index" class="day-row">
                    <el-input v-model="item.category" placeholder="分类" class="day-row__time" />
                    <el-input v-model="item.item_name" placeholder="婚品名称" />
                    <el-input v-model="item.quantity_text" placeholder="数量" class="day-row__qty" />
                    <el-select v-model="item.source_party" class="day-row__source">
                        <el-option
                            v-for="source in sourcePartyOptions"
                            :key="source.value"
                            :label="source.label"
                            :value="source.value"
                        />
                    </el-select>
                    <el-checkbox v-model="item.is_critical_prop" :true-value="1" :false-value="0">
                        贵重
                    </el-checkbox>
                    <el-button link type="danger" @click="dayPlanForm.materials.splice(index, 1)">
                        删除
                    </el-button>
                </div>
            </template>

            <template v-if="dayPlanForm.tpl_type === 'speech_sample'">
                <el-form label-width="92px">
                    <el-form-item label="致辞角色">
                        <el-select v-model="dayPlanForm.speech_role">
                            <el-option
                                v-for="(label, value) in speechRoleLabels"
                                :key="value"
                                :label="label"
                                :value="value"
                            />
                        </el-select>
                    </el-form-item>
                    <el-form-item label="致辞内容">
                        <el-input
                            v-model="dayPlanForm.content_text"
                            type="textarea"
                            :rows="8"
                            placeholder="致辞范本正文"
                        />
                    </el-form-item>
                </el-form>
            </template>

            <template #footer>
                <el-button @click="dayPlanDialogVisible = false">取消</el-button>
                <el-button type="primary" :loading="saving" @click="saveDayPlan">保存</el-button>
            </template>
        </el-dialog>
    </div>
</template>

<script setup lang="ts">
import {
    WEDDING_ACT_LABEL,
    WEDDING_SPEECH_ROLE_LABEL,
    WEDDING_TEMPLATE_VARIABLES
} from '@shared/contracts'
import type {
    WeddingActCode,
    WeddingCeremonyBlockTplDto,
    WeddingCeremonyFlowTplDto,
    WeddingDayPlanTplDto,
    WeddingDayPlanTplType,
    WeddingDirectorCue,
    WeddingMusicCue,
    WeddingMusicTrackDto,
    WeddingOwnerType,
    WeddingSpeechRole
} from '@shared/contracts'
import { ElMessage, ElMessageBox } from 'element-plus'
import { computed, onMounted, reactive, ref } from 'vue'

import {
    weddingArsenalCloneToStaff,
    weddingArsenalImportDefaults,
    weddingArsenalOverview,
    weddingBlockDelete,
    weddingBlockLists,
    weddingBlockSave,
    weddingDayPlanDelete,
    weddingDayPlanLists,
    weddingDayPlanSave,
    weddingFlowDelete,
    weddingFlowLists,
    weddingFlowSave,
    weddingTrackDelete,
    weddingTrackLists,
    weddingTrackSave
} from '@/api/wedding-arsenal'
import type { WeddingArsenalOverview } from '@/api/wedding-arsenal'

import FlowSchemaBuilder from './FlowSchemaBuilder.vue'
import GlobalAudioPreviewBar from './GlobalAudioPreviewBar.vue'
import WaveformCueEditor from './WaveformCueEditor.vue'

type TrackRow = WeddingMusicTrackDto & { can_edit?: boolean }
type BlockRow = WeddingCeremonyBlockTplDto & { can_edit?: boolean }
type DayPlanRow = WeddingDayPlanTplDto

const props = defineProps<{ mode: 'staff' | 'platform' }>()

const mode = computed(() => props.mode)

const activeTab = ref('tracks')
const overview = ref<WeddingArsenalOverview | null>(null)
const tracks = ref<TrackRow[]>([])
const blocks = ref<BlockRow[]>([])
const flows = ref<WeddingCeremonyFlowTplDto[]>([])
const dayPlans = ref<DayPlanRow[]>([])

const trackLoading = ref(false)
const blockLoading = ref(false)
const flowLoading = ref(false)
const dayPlanLoading = ref(false)
const saving = ref(false)
const importing = ref(false)

const trackScope = ref<'all' | 'platform' | 'staff'>('all')
const blockActFilter = ref('')
const dayPlanTypeFilter = ref<WeddingDayPlanTplType | ''>('')
const keyword = ref('')
const trackTagFilter = ref('')

const previewTrack = ref<WeddingMusicTrackDto | null>(null)
const previewCueSec = ref(0)
const previewCueLabel = ref('')
const previewPlaySeq = ref(0)
const previewPlaying = ref(false)

const auditionTrack = (row: TrackRow, sec = 0, label = '') => {
    previewTrack.value = row
    previewCueSec.value = Math.max(0, Number(sec) || 0)
    previewCueLabel.value = label
    previewPlaySeq.value += 1
}

const allTrackTags = computed(() => {
    const set = new Set<string>()
    tracks.value.forEach((t) => (t.scene_tags || []).forEach((tag) => tag && set.add(tag)))
    return Array.from(set)
})

const filteredTracks = computed(() => {
    const kw = keyword.value.trim().toLowerCase()
    return tracks.value.filter((t) => {
        if (trackTagFilter.value && !(t.scene_tags || []).includes(trackTagFilter.value)) return false
        if (!kw) return true
        return (
            t.title.toLowerCase().includes(kw) ||
            (t.subtitle || '').toLowerCase().includes(kw) ||
            (t.scene_tags || []).some((tag) => tag.toLowerCase().includes(kw))
        )
    })
})

const filteredBlocks = computed(() => {
    const kw = keyword.value.trim().toLowerCase()
    if (!kw) return blocks.value
    return blocks.value.filter(
        (b) =>
            b.block_title.toLowerCase().includes(kw) ||
            (b.action_prompt || '').toLowerCase().includes(kw)
    )
})

const filteredFlows = computed(() => {
    const kw = keyword.value.trim().toLowerCase()
    if (!kw) return flows.value
    return flows.value.filter(
        (f) =>
            f.tpl_name.toLowerCase().includes(kw) ||
            (f.style_tag || '').toLowerCase().includes(kw)
    )
})

const statCards = computed(() => [
    {
        tab: 'tracks',
        label: '配乐曲库',
        total: overview.value?.tracks.total ?? 0,
        hint: `公共 ${overview.value?.tracks.platform ?? 0} · 私有 ${overview.value?.tracks.staff ?? 0}`
    },
    {
        tab: 'blocks',
        label: '仪式积木',
        total: overview.value?.blocks.total ?? 0,
        hint: `公共 ${overview.value?.blocks.platform ?? 0} · 私有 ${overview.value?.blocks.staff ?? 0}`
    },
    {
        tab: 'flows',
        label: '整场母版',
        total: overview.value?.flows.total ?? 0,
        hint: `公共 ${overview.value?.flows.platform ?? 0} · 私有 ${overview.value?.flows.staff ?? 0}`
    },
    {
        tab: 'dayPlans',
        label: '管家母版',
        total: overview.value?.day_plans.total ?? 0,
        hint: `公共 ${overview.value?.day_plans.platform ?? 0} · 私有 ${overview.value?.day_plans.staff ?? 0}`
    }
])

const actOptions = computed(
    () =>
        overview.value?.act_options ??
        Object.entries(WEDDING_ACT_LABEL).map(([value, label]) => ({ value, label }))
)

const dayPlanTypeOptions = computed(
    () =>
        overview.value?.day_plan_type_options ?? [
            { value: 'timeline_module', label: '全天时间模块' },
            { value: 'material_pack', label: '备婚物资包' },
            { value: 'speech_sample', label: '致辞范本' }
        ]
)

const moduleKeyOptions = computed(
    () =>
        overview.value?.module_key_options ?? [
            { value: 'pickup_home', label: '接亲出发与回家' },
            { value: 'first_look', label: '初见 / First Look' },
            { value: 'tea_ceremony', label: '敬茶改口' },
            { value: 'rehearsal', label: '仪式彩排' },
            { value: 'banquet', label: '婚宴开席' },
            { value: 'custom', label: '自定义模块' }
        ]
)

const templateVariables = WEDDING_TEMPLATE_VARIABLES.map((key) => ({
    key,
    label: key.replace(/[{}]/g, '')
}))

const timelineRoleOptions = [
    { value: 'mc', label: '主持人' },
    { value: 'butler', label: '管家' },
    { value: 'director', label: '督导' },
    { value: 'parents', label: '父母' },
    { value: 'car_captain', label: '车队队长' },
    { value: 'bridesmaid', label: '伴娘' },
    { value: 'chief', label: '亲友总协调' }
]

const sourcePartyOptions = [
    { value: 'couple', label: '新人' },
    { value: 'hotel', label: '酒店' },
    { value: 'team', label: '团队' }
]

const speechRoleLabels = WEDDING_SPEECH_ROLE_LABEL

const ACT_CODES: WeddingActCode[] = ['act1', 'act2', 'act3', 'act4']

const formatSec = (sec: number) => {
    const safe = Math.max(0, Math.floor(Number(sec) || 0))
    const minute = Math.floor(safe / 60)
    const second = safe % 60
    return `${String(minute).padStart(2, '0')}:${String(second).padStart(2, '0')}`
}

const actLabel = (code: string) =>
    (WEDDING_ACT_LABEL as Record<string, string>)[code] || code || '未定'

const dayPlanTypeLabel = (type: string) =>
    dayPlanTypeOptions.value.find((item) => item.value === type)?.label || type

const moduleLabel = (key: string) =>
    moduleKeyOptions.value.find((item) => item.value === key)?.label || key || '自定义'

const trackTitle = (trackId: number) => {
    if (!trackId) return '未指定'
    return tracks.value.find((track) => track.id === trackId)?.title || `曲目 #${trackId}`
}

const blockTips = (cue: WeddingDirectorCue) => {
    if (!cue) return []
    return [cue.standby_tip, cue.light_tip, cue.mic_tip]
        .filter((tip): tip is string => Boolean(tip))
        .concat(cue.prop_tags || [])
}

const canEditTrack = (row: TrackRow) => row.can_edit === true

const canEditBlock = (row: BlockRow) => row.can_edit !== false && canEditOwned(row)

const canEditOwned = (row: { owner_type: WeddingOwnerType }) =>
    mode.value === 'platform' ? row.owner_type === 'platform' : row.owner_type === 'staff'

const flowActs = (schema: unknown): Array<{
    act_code: string
    act_title?: string
    audio_blocks?: Array<{ track_id?: number; block_titles?: string[]; cue_sec?: number }>
}> => (Array.isArray(schema) ? (schema as any[]) : [])

const dayPlanSummary = (row: DayPlanRow) => {
    const content = (row.content || {}) as Record<string, any>
    if (row.tpl_type === 'timeline_module') {
        return `${Array.isArray(content.nodes) ? content.nodes.length : 0} 个时间节点`
    }
    if (row.tpl_type === 'material_pack') {
        return `${Array.isArray(content.items) ? content.items.length : 0} 项婚品`
    }
    const text = String(content.content_text || '')
    return text ? text.slice(0, 40) : '未填写致辞'
}

// ---------------- 列表加载 ----------------

const loadOverview = async () => {
    try {
        overview.value = await weddingArsenalOverview()
    } catch {
        overview.value = null
    }
}

const loadTracks = async () => {
    trackLoading.value = true
    try {
        const result = await weddingTrackLists({
            all: 1,
            scope: mode.value === 'staff' ? trackScope.value : 'platform'
        })
        tracks.value = result.lists || []
    } catch {
        tracks.value = []
    } finally {
        trackLoading.value = false
    }
}

const loadBlocks = async () => {
    blockLoading.value = true
    try {
        const result = await weddingBlockLists({
            all: 1,
            scope: mode.value === 'staff' ? trackScope.value : 'platform',
            act_code: blockActFilter.value || undefined
        })
        blocks.value = result.lists || []
    } catch {
        blocks.value = []
    } finally {
        blockLoading.value = false
    }
}

const loadFlows = async () => {
    flowLoading.value = true
    try {
        const result = await weddingFlowLists({
            all: 1,
            scope: mode.value === 'staff' ? trackScope.value : 'platform'
        })
        flows.value = result.lists || []
    } catch {
        flows.value = []
    } finally {
        flowLoading.value = false
    }
}

const loadDayPlans = async () => {
    dayPlanLoading.value = true
    try {
        const result = await weddingDayPlanLists({
            all: 1,
            scope: mode.value === 'staff' ? trackScope.value : 'platform',
            tpl_type: dayPlanTypeFilter.value || undefined
        })
        dayPlans.value = result.lists || []
    } catch {
        dayPlans.value = []
    } finally {
        dayPlanLoading.value = false
    }
}

const refreshAll = async () => {
    await Promise.all([loadOverview(), loadTracks(), loadBlocks(), loadFlows(), loadDayPlans()])
}

// ---------------- 配乐曲库 ----------------

interface TrackForm {
    id: number
    title: string
    subtitle: string
    audio_url: string
    audio_file_id: number
    duration_sec: number
    waveform_peaks: number[]
    waveform_status: '' | 'ready' | 'fallback'
    mood_image_url: string
    default_cues: WeddingMusicCue[]
    scene_tags: string[]
    sort: number
    status: 0 | 1
}

const trackDialogVisible = ref(false)
const trackForm = reactive<TrackForm>({
    id: 0,
    title: '',
    subtitle: '',
    audio_url: '',
    audio_file_id: 0,
    duration_sec: 0,
    waveform_peaks: [],
    waveform_status: '',
    mood_image_url: '',
    default_cues: [],
    scene_tags: [],
    sort: 0,
    status: 1
})

const trackWaveformState = reactive<{
    blocking: boolean
    status: 'idle' | 'parsing' | 'ready' | 'fallback' | 'error'
    error: string
}>({
    blocking: false,
    status: 'idle',
    error: ''
})

const handleTrackWaveformState = (state: {
    blocking: boolean
    status: 'idle' | 'parsing' | 'ready' | 'fallback' | 'error'
    error?: string
}) => {
    trackWaveformState.blocking = state.blocking
    trackWaveformState.status = state.status
    trackWaveformState.error = state.error || ''
}

const resetTrackForm = () => {
    Object.assign(trackForm, {
        id: 0,
        title: '',
        subtitle: '',
        audio_url: '',
        audio_file_id: 0,
        duration_sec: 0,
        waveform_peaks: [],
        waveform_status: '',
        mood_image_url: '',
        default_cues: [],
        scene_tags: [],
        sort: 0,
        status: 1
    })
    trackWaveformState.blocking = false
    trackWaveformState.status = 'idle'
    trackWaveformState.error = ''
}

const openTrackDialog = (row?: TrackRow) => {
    resetTrackForm()
    if (row) {
        Object.assign(trackForm, {
            id: row.id,
            title: row.title,
            subtitle: row.subtitle,
            audio_url: row.audio_url,
            audio_file_id: Number(row.audio_file_id) || 0,
            duration_sec: row.duration_sec,
            waveform_peaks: [...(row.waveform_peaks || [])],
            waveform_status: row.waveform_status || '',
            mood_image_url: row.mood_image_url,
            default_cues: (row.default_cues || []).map((cue) => ({ ...cue })),
            scene_tags: [...(row.scene_tags || [])],
            sort: row.sort,
            status: row.status
        })
    }
    trackDialogVisible.value = true
}

const saveTrack = async () => {
    if (trackWaveformState.blocking) {
        ElMessage.warning(
            trackWaveformState.status === 'error'
                ? '音频波形解析未通过，请重新解析或改用估算波形后再保存'
                : '正在解析音频波形，请稍候完成后再保存'
        )
        return
    }
    if (!trackForm.title.trim()) {
        ElMessage.warning('请填写曲目名称')
        return
    }
    if (!trackForm.audio_url.trim()) {
        ElMessage.warning('请上传音频文件')
        return
    }
    saving.value = true
    try {
        await weddingTrackSave({ ...trackForm })
        ElMessage.success('曲目已保存')
        trackDialogVisible.value = false
        await refreshAll()
    } catch {
        // 请求层已提示错误
    } finally {
        saving.value = false
    }
}

// ---------------- 仪式环节积木 ----------------

interface BlockForm {
    id: number
    act_code: WeddingActCode
    block_title: string
    action_prompt: string
    mc_design_tpl: string
    mood_image_url: string
    default_track_id: number
    candidate_track_ids: number[]
    director_cue: Required<WeddingDirectorCue>
    linked_material_keys: string[]
    sort: number
    status: 0 | 1
}

const blockDialogVisible = ref(false)
const blockForm = reactive<BlockForm>({
    id: 0,
    act_code: 'act1',
    block_title: '',
    action_prompt: '',
    mc_design_tpl: '',
    mood_image_url: '',
    default_track_id: 0,
    candidate_track_ids: [],
    director_cue: { standby_tip: '', light_tip: '', mic_tip: '', prop_tags: [] },
    linked_material_keys: [],
    sort: 0,
    status: 1
})

const resetBlockForm = () => {
    Object.assign(blockForm, {
        id: 0,
        act_code: 'act1',
        block_title: '',
        action_prompt: '',
        mc_design_tpl: '',
        mood_image_url: '',
        default_track_id: 0,
        candidate_track_ids: [],
        director_cue: { standby_tip: '', light_tip: '', mic_tip: '', prop_tags: [] },
        linked_material_keys: [],
        sort: 0,
        status: 1
    })
}

const openBlockDialog = (row?: BlockRow) => {
    resetBlockForm()
    if (row) {
        Object.assign(blockForm, {
            id: row.id,
            act_code: row.act_code,
            block_title: row.block_title,
            action_prompt: row.action_prompt,
            mc_design_tpl: row.mc_design_tpl,
            mood_image_url: row.mood_image_url,
            default_track_id: row.default_track_id,
            candidate_track_ids: [...(row.candidate_track_ids || [])],
            director_cue: {
                standby_tip: row.director_cue?.standby_tip || '',
                light_tip: row.director_cue?.light_tip || '',
                mic_tip: row.director_cue?.mic_tip || '',
                prop_tags: [...(row.director_cue?.prop_tags || [])]
            },
            linked_material_keys: [...(row.linked_material_keys || [])],
            sort: row.sort,
            status: row.status
        })
    }
    blockDialogVisible.value = true
}

const appendTemplateVariable = (variable: string) => {
    blockForm.mc_design_tpl = `${blockForm.mc_design_tpl}${variable}`
}

const saveBlock = async () => {
    if (!blockForm.block_title.trim()) {
        ElMessage.warning('请填写环节积木标题')
        return
    }
    saving.value = true
    try {
        await weddingBlockSave({ ...blockForm })
        ElMessage.success('环节积木已保存')
        blockDialogVisible.value = false
        await refreshAll()
    } catch {
        // 请求层已提示错误
    } finally {
        saving.value = false
    }
}

// ---------------- 整场仪式组合母版 ----------------

interface FlowAudioBlock {
    track_id: number
    block_titles: string[]
    cue_sec: number
    cue_button_label: string
}

interface FlowAct {
    act_code: WeddingActCode
    act_title: string
    audio_blocks: FlowAudioBlock[]
}

interface FlowForm {
    id: number
    tpl_name: string
    style_tag: string
    acts_schema: FlowAct[]
    is_default: 0 | 1
    sort: number
    status: 0 | 1
}

const defaultFlowActs = (): FlowAct[] =>
    ACT_CODES.map((code) => ({ act_code: code, act_title: '', audio_blocks: [] }))

const normalizeFlowActs = (raw: unknown): FlowAct[] => {
    if (!Array.isArray(raw)) return defaultFlowActs()
    return ACT_CODES.map((code, index) => {
        const item = (raw[index] || {}) as Record<string, any>
        const audioBlocks: FlowAudioBlock[] = Array.isArray(item.audio_blocks)
            ? item.audio_blocks.map((block: any) => ({
                  track_id: Number(block.track_id) || 0,
                  block_titles: Array.isArray(block.block_titles) ? block.block_titles : [],
                  cue_sec: Number(block.cue_sec) || 0,
                  cue_button_label: String(block.cue_button_label || '')
              }))
            : []
        return {
            act_code: code,
            act_title: String(item.act_title || ''),
            audio_blocks: audioBlocks
        }
    })
}

const flowDialogVisible = ref(false)
const flowForm = reactive<FlowForm>({
    id: 0,
    tpl_name: '',
    style_tag: '',
    acts_schema: defaultFlowActs(),
    is_default: 0,
    sort: 0,
    status: 1
})

const resetFlowForm = () => {
    Object.assign(flowForm, {
        id: 0,
        tpl_name: '',
        style_tag: '',
        acts_schema: defaultFlowActs(),
        is_default: 0,
        sort: 0,
        status: 1
    })
}

const openFlowDialog = (row?: WeddingCeremonyFlowTplDto) => {
    resetFlowForm()
    if (row) {
        Object.assign(flowForm, {
            id: row.id,
            tpl_name: row.tpl_name,
            style_tag: row.style_tag,
            acts_schema: normalizeFlowActs(row.acts_schema),
            is_default: row.is_default,
            sort: row.sort,
            status: row.status as 0 | 1
        })
    }
    flowDialogVisible.value = true
}

const saveFlow = async () => {
    if (!flowForm.tpl_name.trim()) {
        ElMessage.warning('请填写母版名称')
        return
    }
    saving.value = true
    try {
        await weddingFlowSave({ ...flowForm })
        ElMessage.success('整场母版已保存')
        flowDialogVisible.value = false
        await refreshAll()
    } catch {
        // 请求层已提示错误
    } finally {
        saving.value = false
    }
}

// ---------------- 管家全天母版 ----------------

interface TimelineNodeForm {
    base_time: string
    title: string
    location_name: string
    visible_roles: string[]
    role_tips_text: string
}

interface MaterialItemForm {
    category: string
    item_name: string
    quantity_text: string
    source_party: 'couple' | 'hotel' | 'team'
    is_critical_prop: 0 | 1
}

interface DayPlanForm {
    id: number
    tpl_type: WeddingDayPlanTplType
    module_key: string
    tpl_name: string
    sort: number
    status: 0 | 1
    nodes: TimelineNodeForm[]
    materials: MaterialItemForm[]
    speech_role: WeddingSpeechRole
    content_text: string
}

const emptyNode = (): TimelineNodeForm => ({
    base_time: '',
    title: '',
    location_name: '',
    visible_roles: ['butler', 'director'],
    role_tips_text: ''
})

const emptyMaterial = (): MaterialItemForm => ({
    category: 'ceremony',
    item_name: '',
    quantity_text: '',
    source_party: 'couple',
    is_critical_prop: 0
})

const dayPlanDialogVisible = ref(false)
const dayPlanForm = reactive<DayPlanForm>({
    id: 0,
    tpl_type: 'timeline_module',
    module_key: '',
    tpl_name: '',
    sort: 0,
    status: 1,
    nodes: [emptyNode()],
    materials: [emptyMaterial()],
    speech_role: 'groom_vow',
    content_text: ''
})

const resetDayPlanForm = () => {
    Object.assign(dayPlanForm, {
        id: 0,
        tpl_type: 'timeline_module',
        module_key: '',
        tpl_name: '',
        sort: 0,
        status: 1,
        nodes: [emptyNode()],
        materials: [emptyMaterial()],
        speech_role: 'groom_vow',
        content_text: ''
    })
}

const roleTipsText = (tips: unknown) => {
    if (!tips || typeof tips !== 'object') return ''
    return Object.values(tips as Record<string, string>)
        .filter(Boolean)
        .join(' / ')
}

const openDayPlanDialog = (row?: DayPlanRow) => {
    resetDayPlanForm()
    if (row) {
        const content = (row.content || {}) as Record<string, any>
        Object.assign(dayPlanForm, {
            id: row.id,
            tpl_type: row.tpl_type,
            module_key: row.module_key,
            tpl_name: row.tpl_name,
            sort: row.sort,
            status: row.status as 0 | 1
        })
        if (row.tpl_type === 'timeline_module') {
            dayPlanForm.nodes = (Array.isArray(content.nodes) ? content.nodes : []).map(
                (node: any) => ({
                    base_time: String(node.base_time || ''),
                    title: String(node.title || ''),
                    location_name: String(node.location_name || ''),
                    visible_roles: Array.isArray(node.visible_roles) ? node.visible_roles : [],
                    role_tips_text: roleTipsText(node.role_tips)
                })
            )
            if (!dayPlanForm.nodes.length) dayPlanForm.nodes = [emptyNode()]
        } else if (row.tpl_type === 'material_pack') {
            dayPlanForm.materials = (Array.isArray(content.items) ? content.items : []).map(
                (item: any) => ({
                    category: String(item.category || ''),
                    item_name: String(item.item_name || ''),
                    quantity_text: String(item.quantity_text || ''),
                    source_party: (['couple', 'hotel', 'team'].includes(item.source_party)
                        ? item.source_party
                        : 'couple') as 'couple' | 'hotel' | 'team',
                    is_critical_prop: Number(item.is_critical_prop) === 1 ? 1 : 0
                })
            )
            if (!dayPlanForm.materials.length) dayPlanForm.materials = [emptyMaterial()]
        } else {
            dayPlanForm.speech_role = (content.speech_role || 'groom_vow') as WeddingSpeechRole
            dayPlanForm.content_text = String(content.content_text || '')
        }
    }
    dayPlanDialogVisible.value = true
}

const addTimelineNode = () => {
    dayPlanForm.nodes.push(emptyNode())
}

const addMaterialItem = () => {
    dayPlanForm.materials.push(emptyMaterial())
}

const saveDayPlan = async () => {
    if (!dayPlanForm.tpl_name.trim()) {
        ElMessage.warning('请填写母版名称')
        return
    }
    let content: Record<string, unknown>
    if (dayPlanForm.tpl_type === 'timeline_module') {
        content = {
            nodes: dayPlanForm.nodes.map((node, index) => ({
                base_time: node.base_time,
                title: node.title,
                location_name: node.location_name,
                visible_roles: node.visible_roles,
                role_tips: node.role_tips_text ? { butler: node.role_tips_text } : {},
                sort: (dayPlanForm.nodes.length - index) * 10
            }))
        }
    } else if (dayPlanForm.tpl_type === 'material_pack') {
        content = {
            items: dayPlanForm.materials.map((item) => ({
                category: item.category,
                item_name: item.item_name,
                quantity_text: item.quantity_text,
                source_party: item.source_party,
                is_critical_prop: item.is_critical_prop
            }))
        }
    } else {
        content = {
            speech_role: dayPlanForm.speech_role,
            content_text: dayPlanForm.content_text
        }
    }

    saving.value = true
    try {
        await weddingDayPlanSave({
            id: dayPlanForm.id,
            tpl_type: dayPlanForm.tpl_type,
            module_key: dayPlanForm.module_key,
            tpl_name: dayPlanForm.tpl_name,
            content,
            sort: dayPlanForm.sort,
            status: dayPlanForm.status
        })
        ElMessage.success('管家母版已保存')
        dayPlanDialogVisible.value = false
        await refreshAll()
    } catch {
        // 请求层已提示错误
    } finally {
        saving.value = false
    }
}

// ---------------- 删除 / 复制 / 导入 ----------------

const handleDelete = async (
    kind: 'track' | 'block' | 'flow' | 'day_plan',
    row: { id: number }
) => {
    try {
        await ElMessageBox.confirm('删除后不可恢复，确认删除？', '提示', {
            type: 'warning'
        })
    } catch {
        return
    }
    try {
        if (kind === 'track') await weddingTrackDelete({ id: row.id })
        if (kind === 'block') await weddingBlockDelete({ id: row.id })
        if (kind === 'flow') await weddingFlowDelete({ id: row.id })
        if (kind === 'day_plan') await weddingDayPlanDelete({ id: row.id })
        ElMessage.success('已删除')
        await refreshAll()
    } catch {
        // 请求层已提示错误
    }
}

const handleCloneTrack = async (row: TrackRow) => {
    try {
        await weddingArsenalCloneToStaff({ kind: 'track', source_id: row.id })
        ElMessage.success('已复制到我的曲库')
        await refreshAll()
    } catch {
        // 请求层已提示错误
    }
}

const handleImportDefaults = async () => {
    importing.value = true
    try {
        const result = await weddingArsenalImportDefaults()
        ElMessage.success(
            `已导入积木 ${result.blocks_added} · 整场 ${result.flows_added} · 管家 ${result.day_plans_added}`
        )
        await refreshAll()
    } catch {
        // 请求层已提示错误
    } finally {
        importing.value = false
    }
}

onMounted(() => {
    void refreshAll()
})
</script>

<style scoped lang="scss">
.arsenal {
    display: flex;
    flex-direction: column;
    gap: 12px;
}

.arsenal__header {
    display: flex;
    gap: 16px;
    align-items: center;
    justify-content: space-between;
}

.arsenal__stats {
    display: grid;
    flex: 1;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 10px;
}

.arsenal__stat {
    display: flex;
    flex-direction: column;
    padding: 10px 14px;
    background: var(--el-fill-color-lighter);
    border-radius: 8px;
}

.arsenal__stat-label {
    font-size: 12px;
    color: var(--el-text-color-secondary);
}

.arsenal__stat-value {
    font-size: 22px;
    line-height: 1.4;
}

.arsenal__stat-hint {
    font-size: 12px;
    color: var(--el-text-color-placeholder);
}

.arsenal__actions {
    display: flex;
    gap: 10px;
    align-items: center;
}

.arsenal__scope {
    width: 130px;
}

.arsenal__body {
    border: none;
}

.cell-title {
    display: flex;
    gap: 8px;
    align-items: center;
    font-weight: 500;
}

.cell-sub {
    font-size: 12px;
    color: var(--el-text-color-secondary);
}

.chip-line {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    align-items: center;
}

.mini-chip {
    padding: 2px 8px;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 12px;
    color: var(--el-text-color-regular);
    background: var(--el-fill-color-light);
    border-radius: 999px;
}

.row-audio {
    width: 220px;
    height: 32px;
}

.add-btn {
    margin-top: 12px;
}

.filter-line {
    margin-bottom: 12px;
}

.mc-editor {
    display: flex;
    flex-direction: column;
    gap: 8px;
    width: 100%;
}

.flow-acts {
    display: flex;
    flex-direction: column;
    gap: 14px;
}

.flow-act {
    padding: 12px;
    background: var(--el-fill-color-lighter);
    border-radius: 8px;
}

.flow-act__head {
    display: flex;
    gap: 10px;
    align-items: center;
    margin-bottom: 10px;
}

.flow-act__index {
    margin-left: 10px;
    font-size: 12px;
    color: var(--el-text-color-placeholder);
}

.flow-block-wrap {
    margin-bottom: 10px;
}

.flow-block {
    display: grid;
    grid-template-columns: 180px 1fr 110px 150px 44px;
    gap: 8px;
    align-items: center;
}

.flow-block__order {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    align-items: center;
    margin-top: 6px;
}

.flow-block__order .el-button {
    height: auto;
    padding: 0 2px;
}

.section-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin: 8px 0;
    font-weight: 500;
}

.day-row {
    display: grid;
    grid-template-columns: 90px 1fr 1fr 150px 1fr 48px;
    gap: 8px;
    align-items: center;
    margin-bottom: 8px;
}

.day-row__qty {
    width: 100%;
}

.day-row__source {
    width: 100%;
}
.arsenal__stat {
    cursor: pointer;
    transition: border-color 0.16s ease, box-shadow 0.16s ease;

    &.is-active {
        border-color: #c6a15b;
        box-shadow: 0 4px 14px rgba(198, 161, 91, 0.14);
    }
}

.arsenal__search {
    width: 240px;
}

.arsenal__tag-filter {
    width: 200px;
}

.mini-chip--btn {
    border: 1px solid rgba(198, 161, 91, 0.35);
    background: rgba(198, 161, 91, 0.1);
    color: #8a6424;
    cursor: pointer;
    transition: background 0.15s ease;

    &:hover {
        background: rgba(198, 161, 91, 0.24);
    }
}

.filter-line {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 12px;
}
</style>
