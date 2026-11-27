package com.example.ui.viewmodel

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.example.data.ai.DetectedKeywordCluster
import com.example.data.ai.IncomingKeywordDetector
import com.example.data.ai.SuggestedReplyTemplate
import com.example.data.ai.SuggestedTemplateTone
import com.example.data.ai.TemplateSuggestionEngine
import com.example.data.ai.TemplateSuggestionRequest
import com.example.data.local.dao.ReplyLogDao
import com.example.data.local.dao.ReplyRuleDao
import com.example.data.local.entity.MatchType
import com.example.data.local.entity.ReplyRuleEntity
import com.example.data.local.entity.ReplyTemplateEntity
import com.example.data.repository.AutoMateRepository
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.launch
import javax.inject.Inject

sealed interface TemplateSuggestionsResultState {
    data object Idle : TemplateSuggestionsResultState
    data object Loading : TemplateSuggestionsResultState
    data class Success(val suggestions: List<SuggestedReplyTemplate>) : TemplateSuggestionsResultState
    data class Error(val message: String) : TemplateSuggestionsResultState
}

data class TemplateSuggestionsUiState(
    val detectedKeywords: List<DetectedKeywordCluster> = emptyList(),
    val selectedKeywords: Set<String> = emptySet(),
    val customKeywordsInput: String = "",
    val customSampleMessage: String = "",
    val businessContext: String = "",
    val selectedTone: SuggestedTemplateTone = SuggestedTemplateTone.FRIENDLY_PRO,
    val resultState: TemplateSuggestionsResultState = TemplateSuggestionsResultState.Idle,
    val savedTemplateTitles: Set<String> = emptySet(),
    val savedRuleKeywords: Set<String> = emptySet(),
    val statusMessage: String? = null
)

@HiltViewModel
class TemplateSuggestionsViewModel @Inject constructor(
    replyLogDao: ReplyLogDao,
    replyRuleDao: ReplyRuleDao,
    private val autoMateRepository: AutoMateRepository,
    private val suggestionEngine: TemplateSuggestionEngine
) : ViewModel() {

    private val selectedKeywordsFlow = MutableStateFlow<Set<String>>(emptySet())
    private val customKeywordsFlow = MutableStateFlow("")
    private val customSampleFlow = MutableStateFlow("")
    private val businessContextFlow = MutableStateFlow("")
    private val toneFlow = MutableStateFlow(SuggestedTemplateTone.FRIENDLY_PRO)
    private val resultStateFlow = MutableStateFlow<TemplateSuggestionsResultState>(TemplateSuggestionsResultState.Idle)
    private val savedTemplatesFlow = MutableStateFlow<Set<String>>(emptySet())
    private val savedRulesFlow = MutableStateFlow<Set<String>>(emptySet())
    private val statusMessageFlow = MutableStateFlow<String?>(null)

    private var autoInitializedSelection = false

    private val inputsFlow = combine(
        selectedKeywordsFlow,
        customKeywordsFlow,
        customSampleFlow,
        businessContextFlow,
        toneFlow
    ) { selected, customKw, sample, ctx, tone ->
        SuggestionInputsBundle(selected, customKw, sample, ctx, tone)
    }

    private val statusBundleFlow = combine(
        resultStateFlow,
        savedTemplatesFlow,
        savedRulesFlow,
        statusMessageFlow
    ) { resultState, savedTpls, savedRules, statusMsg ->
        SuggestionStatusBundle(resultState, savedTpls, savedRules, statusMsg)
    }

    val uiState: StateFlow<TemplateSuggestionsUiState> = combine(
        replyLogDao.observeAllLogs(),
        replyRuleDao.observeAllRules(),
        autoMateRepository.templatesFlow,
        inputsFlow,
        statusBundleFlow
    ) { logs, rules, existingTemplates, inputs, status ->
        val clusters = IncomingKeywordDetector.extractDetectedKeywords(logs = logs, rules = rules)
        if (!autoInitializedSelection && clusters.isNotEmpty() && inputs.selected.isEmpty()) {
            autoInitializedSelection = true
            selectedKeywordsFlow.value = clusters.take(3).map { it.keyword }.toSet()
        }
        val activeSelected = selectedKeywordsFlow.value
        val existingTitles = existingTemplates.map { it.title }.toSet()

        TemplateSuggestionsUiState(
            detectedKeywords = clusters,
            selectedKeywords = activeSelected,
            customKeywordsInput = inputs.customKeywords,
            customSampleMessage = inputs.sampleMessage,
            businessContext = inputs.businessContext,
            selectedTone = inputs.tone,
            resultState = status.resultState,
            savedTemplateTitles = status.savedTemplates + existingTitles,
            savedRuleKeywords = status.savedRules,
            statusMessage = status.statusMessage
        )
    }.stateIn(
        scope = viewModelScope,
        started = SharingStarted.WhileSubscribed(5_000),
        initialValue = TemplateSuggestionsUiState()
    )

    fun toggleKeyword(keyword: String) {
        val current = selectedKeywordsFlow.value.toMutableSet()
        if (!current.add(keyword)) {
            current.remove(keyword)
        }
        selectedKeywordsFlow.value = current
    }

    fun updateCustomKeywords(value: String) {
        customKeywordsFlow.value = value
    }

    fun updateCustomSampleMessage(value: String) {
        customSampleFlow.value = value
    }

    fun updateBusinessContext(value: String) {
        businessContextFlow.value = value
    }

    fun selectTone(tone: SuggestedTemplateTone) {
        toneFlow.value = tone
    }

    fun consumeStatusMessage() {
        statusMessageFlow.value = null
    }

    fun generateSuggestions() {
        val snapshot = uiState.value
        val manualKeywords = snapshot.customKeywordsInput
            .split(',', '،', '\n')
            .map { it.trim() }
            .filter { it.isNotEmpty() }

        val targetKeywords = (snapshot.selectedKeywords + manualKeywords)
            .map { it.trim() }
            .filter { it.isNotEmpty() }
            .distinct()

        val logSamples = snapshot.detectedKeywords
            .filter { it.keyword in targetKeywords }
            .flatMap { it.sampleMessages }
            .distinct()

        val allSamples = buildList {
            if (snapshot.customSampleMessage.isNotBlank()) {
                add(snapshot.customSampleMessage.trim())
            }
            addAll(logSamples)
        }.distinct().take(8)

        viewModelScope.launch {
            resultStateFlow.value = TemplateSuggestionsResultState.Loading
            try {
                val request = TemplateSuggestionRequest(
                    keywords = targetKeywords,
                    sampleIncomingMessages = allSamples,
                    existingTemplateTitles = snapshot.savedTemplateTitles.toList(),
                    tone = snapshot.selectedTone,
                    businessContext = snapshot.businessContext
                )
                val result = suggestionEngine.suggestTemplates(request)
                result.fold(
                    onSuccess = { suggestions ->
                        resultStateFlow.value = TemplateSuggestionsResultState.Success(suggestions)
                    },
                    onFailure = { error ->
                        resultStateFlow.value = TemplateSuggestionsResultState.Error(
                            error.localizedMessage ?: "تعذر إنشاء اقتراحات القوالب عبر Gemini."
                        )
                    }
                )
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                resultStateFlow.value = TemplateSuggestionsResultState.Error(
                    e.localizedMessage ?: "حدث خطأ غير متوقع أثناء الاتصال بنموذج Gemini."
                )
            }
        }
    }

    fun saveAsTemplate(suggestion: SuggestedReplyTemplate) {
        viewModelScope.launch {
            val entity = ReplyTemplateEntity(
                title = suggestion.title,
                category = suggestion.category,
                body = suggestion.body,
                replyType = ReplyRuleEntity.REPLY_TYPE_TEXT
            )
            autoMateRepository.upsertTemplate(entity)
            savedTemplatesFlow.value = savedTemplatesFlow.value + suggestion.title
            statusMessageFlow.value = "تم حفظ القالب «${suggestion.title}» في مكتبة القوالب"
        }
    }

    fun saveAsTemplateAndRule(suggestion: SuggestedReplyTemplate) {
        viewModelScope.launch {
            val templateId = autoMateRepository.upsertTemplate(
                ReplyTemplateEntity(
                    title = suggestion.title,
                    category = suggestion.category,
                    body = suggestion.body,
                    replyType = ReplyRuleEntity.REPLY_TYPE_TEXT
                )
            )
            val ruleKeyword = suggestion.detectedKeyword.trim().ifBlank { suggestion.title }
            autoMateRepository.upsertRule(
                ReplyRuleEntity(
                    keyword = ruleKeyword,
                    replyText = suggestion.body,
                    matchType = MatchType.CONTAINS,
                    replyType = ReplyRuleEntity.REPLY_TYPE_TEXT,
                    templateId = templateId,
                    isEnabled = true
                )
            )
            savedTemplatesFlow.value = savedTemplatesFlow.value + suggestion.title
            savedRulesFlow.value = savedRulesFlow.value + ruleKeyword
            statusMessageFlow.value = "تم حفظ القالب وتفعيل قاعدة الرد للكلمة «$ruleKeyword»"
        }
    }

    private data class SuggestionInputsBundle(
        val selected: Set<String>,
        val customKeywords: String,
        val sampleMessage: String,
        val businessContext: String,
        val tone: SuggestedTemplateTone
    )

    private data class SuggestionStatusBundle(
        val resultState: TemplateSuggestionsResultState,
        val savedTemplates: Set<String>,
        val savedRules: Set<String>,
        val statusMessage: String?
    )
}
