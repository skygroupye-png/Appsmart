package com.example.data.ai

import android.util.Log
import com.example.data.local.entity.ReplyTemplateEntity
import com.google.firebase.Firebase
import com.google.firebase.ai.ai
import com.google.firebase.ai.type.GenerativeBackend
import com.google.firebase.ai.type.Schema
import com.google.firebase.ai.type.generationConfig
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.TimeoutCancellationException
import kotlinx.coroutines.withTimeout
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.Json
import javax.inject.Inject
import javax.inject.Singleton

private const val TAG = "GeminiTemplateSuggest"
private const val DEFAULT_MODEL_NAME = "gemini-3.8-flash"
private const val INFERENCE_TIMEOUT_MS = 60_000L

enum class SuggestedTemplateTone(val labelAr: String, val promptInstruction: String) {
    FRIENDLY_PRO(
        labelAr = "ودود واحترافي",
        promptInstruction = "Warm, welcoming, helpful, and professional customer service tone."
    ),
    CONCISE_DIRECT(
        labelAr = "مباشر ومختصر",
        promptInstruction = "Crisp, clear, and concise tone optimized for quick WhatsApp reading."
    ),
    FORMAL(
        labelAr = "رسمي",
        promptInstruction = "Polite, formal business Arabic/English suitable for official accounts."
    ),
    SALES_PERSUASIVE(
        labelAr = "تسويقي وتحفيزي",
        promptInstruction = "Engaging, value-focused sales assistant tone encouraging the customer to reply or order."
    )
}

data class SuggestedReplyTemplate(
    val title: String,
    val category: String,
    val detectedKeyword: String,
    val body: String,
    val rationale: String,
    val toneLabel: String
)

data class TemplateSuggestionRequest(
    val keywords: List<String>,
    val sampleIncomingMessages: List<String> = emptyList(),
    val existingTemplateTitles: List<String> = emptyList(),
    val tone: SuggestedTemplateTone = SuggestedTemplateTone.FRIENDLY_PRO,
    val businessContext: String = ""
)

interface TemplateSuggestionEngine {
    suspend fun suggestTemplates(
        request: TemplateSuggestionRequest
    ): Result<List<SuggestedReplyTemplate>>
}

@Singleton
class GeminiTemplateSuggestionService @Inject constructor() : TemplateSuggestionEngine {

    private val responseSchema by lazy {
        Schema.obj(
            properties = mapOf(
                "suggestions" to Schema.array(
                    items = Schema.obj(
                        properties = mapOf(
                            "title" to Schema.string(
                                description = "Short descriptive title for the auto-reply template"
                            ),
                            "category" to Schema.enumeration(
                                values = ReplyTemplateEntity.DEFAULT_CATEGORIES,
                                description = "Template category matching one of the app's categories"
                            ),
                            "detectedKeyword" to Schema.string(
                                description = "The primary detected keyword from incoming messages that this template handles"
                            ),
                            "body" to Schema.string(
                                description = "Personalized auto-reply template body using {{sender_name}} or {{message}} placeholders where helpful"
                            ),
                            "rationale" to Schema.string(
                                description = "Brief explanation of why this template fits the detected keyword and incoming messages"
                            )
                        )
                    ),
                    description = "List of 3 to 5 personalized auto-reply template suggestions"
                )
            )
        )
    }

    private val model by lazy {
        Firebase.ai(backend = GenerativeBackend.googleAI()).generativeModel(
            modelName = DEFAULT_MODEL_NAME,
            generationConfig = generationConfig {
                temperature = 0.6f
                responseMimeType = "application/json"
                responseSchema = this@GeminiTemplateSuggestionService.responseSchema
            }
        )
    }

    override suspend fun suggestTemplates(
        request: TemplateSuggestionRequest
    ): Result<List<SuggestedReplyTemplate>> {
        val normalizedKeywords = request.keywords
            .map { it.trim() }
            .filter { it.isNotEmpty() }
            .distinct()

        if (normalizedKeywords.isEmpty() && request.sampleIncomingMessages.none { it.isNotBlank() }) {
            return Result.failure(
                IllegalArgumentException("يرجى اختيار كلمة مفتاحية واحدة على الأقل أو إدخال نص رسالة واردة.")
            )
        }

        val prompt = buildPrompt(request, normalizedKeywords)

        return try {
            val response = withTimeout(INFERENCE_TIMEOUT_MS) {
                model.generateContent(prompt)
            }
            val jsonText = response.text?.trim()
            if (jsonText.isNullOrEmpty()) {
                Result.failure(
                    IllegalStateException("أعاد نموذج Gemini استجابة فارغة. يرجى المحاولة مرة أخرى.")
                )
            } else {
                val parsed = parseSuggestionsJson(jsonText, request.tone.labelAr)
                if (parsed.isEmpty()) {
                    Result.failure(
                        IllegalStateException("لم يتم العثور على قوالب مقترحة في استجابة Gemini.")
                    )
                } else {
                    Result.success(parsed)
                }
            }
        } catch (e: TimeoutCancellationException) {
            Log.e(TAG, "Gemini template suggestion timed out", e)
            Result.failure(
                IllegalStateException("انتهت مهلة الاتصال بنموذج Gemini بعد 60 ثانية. يرجى المحاولة مجدداً.")
            )
        } catch (e: CancellationException) {
            throw e
        } catch (e: Exception) {
            Log.e(TAG, "Gemini template suggestion failed", e)
            Result.failure(e)
        }
    }

    internal fun buildPrompt(
        request: TemplateSuggestionRequest,
        keywords: List<String>
    ): String {
        val keywordsBlock = if (keywords.isNotEmpty()) {
            keywords.joinToString(", ")
        } else {
            "(استخرج الكلمات المفتاحية من عينات الرسائل الواردة أدناه)"
        }

        val samplesBlock = if (request.sampleIncomingMessages.isNotEmpty()) {
            request.sampleIncomingMessages
                .filter { it.isNotBlank() }
                .take(8)
                .joinToString("\n") { "- $it" }
        } else {
            "- (لا توجد رسائل نموذجية محددة؛ أنشئ القوالب استناداً إلى الكلمات المفتاحية)"
        }

        val existingBlock = if (request.existingTemplateTitles.isNotEmpty()) {
            request.existingTemplateTitles.take(10).joinToString(", ")
        } else {
            "لا يوجد"
        }

        val contextBlock = request.businessContext.trim().ifBlank {
            "تطبيق رد تلقائي ذكي لخدمة العملاء والمبيعات على واتساب وتطبيقات المراسلة"
        }

        return """
You are an expert customer-support and WhatsApp automation copywriter inside the AutoMate AI Android app.
Task: Suggest 3 to 5 personalized, high-converting auto-reply templates tailored to the keywords detected in incoming customer messages.

Requirements:
1. Match the dominant language of the detected keywords and sample messages (Arabic by default if Arabic keywords/messages are present, or English if English).
2. Tone: ${request.tone.labelAr} (${request.tone.promptInstruction}).
3. Use AutoMate AI personalization placeholders inside `body` naturally when appropriate:
   - `{{sender_name}}` for the customer's name
   - `{{message}}` only if quoting their inquiry makes sense
   Never invent unsupported placeholders.
4. Do not fabricate exact prices, tracking numbers, or store policies unless stated in the business context; use clear bracketed hints like `[أدخل السعر]` if needed.
5. `detectedKeyword` must cleanly map each suggested template to one of the detected keywords so the user can attach it directly as a rule.
6. Avoid repeating existing templates: [$existingBlock].

Business Context: $contextBlock
Detected Keywords: $keywordsBlock
Recent Incoming Messages:
$samplesBlock
        """.trimIndent()
    }

    private val jsonParser = Json {
        ignoreUnknownKeys = true
        isLenient = true
    }

    internal fun parseSuggestionsJson(
        jsonString: String,
        toneLabel: String
    ): List<SuggestedReplyTemplate> {
        val payload = jsonParser.decodeFromString<GeminiSuggestionsPayload>(jsonString)
        return payload.suggestions.mapNotNull { item ->
            val title = item.title.trim()
            val body = item.body.trim()
            if (title.isEmpty() || body.isEmpty()) return@mapNotNull null

            val rawCategory = item.category.trim()
            val category = if (rawCategory in ReplyTemplateEntity.DEFAULT_CATEGORIES) {
                rawCategory
            } else {
                ReplyTemplateEntity.CATEGORY_GENERAL
            }
            SuggestedReplyTemplate(
                title = title,
                category = category,
                detectedKeyword = item.detectedKeyword.trim(),
                body = body,
                rationale = item.rationale.trim(),
                toneLabel = toneLabel
            )
        }
    }

    @Serializable
    private data class GeminiSuggestionsPayload(
        val suggestions: List<GeminiSuggestionDto> = emptyList()
    )

    @Serializable
    private data class GeminiSuggestionDto(
        val title: String = "",
        val category: String = ReplyTemplateEntity.CATEGORY_GENERAL,
        val detectedKeyword: String = "",
        val body: String = "",
        val rationale: String = ""
    )
}
