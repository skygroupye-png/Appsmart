package com.example

import com.example.data.ai.GeminiTemplateSuggestionService
import com.example.data.ai.IncomingKeywordDetector
import com.example.data.ai.SuggestedTemplateTone
import com.example.data.ai.TemplateSuggestionRequest
import com.example.data.local.entity.ReplyLogEntity
import com.example.data.local.entity.ReplyRuleEntity
import com.example.data.local.entity.ReplyTemplateEntity
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class GeminiTemplateSuggestionTest {

    @Test
    fun `extractDetectedKeywords ranks unanswered and frequent incoming keywords above stop words`() {
        val logs = listOf(
            ReplyLogEntity(
                senderName = "A",
                packageName = "com.whatsapp",
                incomingMessage = "كم سعر الشحن لمدينة الرياض؟",
                sentReply = "",
                isGroup = false,
                deliveryMethod = "NO_MATCH",
                timestamp = 1000L
            ),
            ReplyLogEntity(
                senderName = "B",
                packageName = "com.whatsapp",
                incomingMessage = "هل الشحن مجاني اليوم؟",
                sentReply = "",
                isGroup = false,
                deliveryMethod = "NO_MATCH",
                timestamp = 2000L
            ),
            ReplyLogEntity(
                senderName = "C",
                packageName = "com.whatsapp",
                incomingMessage = "موقع الفرع بالضبط",
                sentReply = "الرياض العليا",
                isGroup = false,
                deliveryMethod = "DirectReply",
                matchedRuleKeyword = "موقع",
                timestamp = 3000L
            )
        )
        val rules = listOf(
            ReplyRuleEntity(keyword = "موقع", replyText = "الرياض العليا")
        )

        val clusters = IncomingKeywordDetector.extractDetectedKeywords(logs = logs, rules = rules)
        val keywords = clusters.map { it.keyword }

        assertTrue(keywords.any { it.contains("شحن") || it.contains("الشحن") })
        assertFalse(keywords.contains("هل"))
        assertFalse(keywords.contains("كم"))

        val shippingCluster = clusters.first { it.keyword.contains("شحن") || it.keyword.contains("الشحن") }
        assertEquals(2, shippingCluster.occurrenceCount)
        assertEquals(2, shippingCluster.unansweredCount)
        assertFalse(shippingCluster.isExistingRule)

        val locationCluster = clusters.first { it.keyword == "موقع" }
        assertTrue(locationCluster.isExistingRule)
    }

    @Test
    fun `parseSuggestionsJson parses structured Gemini schema response cleanly`() {
        val service = GeminiTemplateSuggestionService()
        val json = """
            {
              "suggestions": [
                {
                  "title": "رد الشحن السريع",
                  "category": "الشحن والتوصيل",
                  "detectedKeyword": "الشحن",
                  "body": "أهلاً {{sender_name}}، الشحن متاح لجميع المدن خلال 24-48 ساعة.",
                  "rationale": "يعالج استفسارات العملاء المتكررة حول الشحن."
                },
                {
                  "title": "تصنيف غير معروف",
                  "category": "غير موجود",
                  "detectedKeyword": "الضمان",
                  "body": "مرحباً {{sender_name}}، جميع المنتجات مشمولة بالضمان.",
                  "rationale": "يوضح سياسة الضمان."
                }
              ]
            }
        """.trimIndent()

        val suggestions = service.parseSuggestionsJson(
            jsonString = json,
            toneLabel = SuggestedTemplateTone.FRIENDLY_PRO.labelAr
        )

        assertEquals(2, suggestions.size)
        assertEquals("رد الشحن السريع", suggestions[0].title)
        assertEquals(ReplyTemplateEntity.CATEGORY_SHIPPING, suggestions[0].category)
        assertEquals("الشحن", suggestions[0].detectedKeyword)
        assertTrue(suggestions[0].body.contains("{{sender_name}}"))

        // Unknown category falls back cleanly to CATEGORY_GENERAL
        assertEquals(ReplyTemplateEntity.CATEGORY_GENERAL, suggestions[1].category)
    }

    @Test
    fun `buildPrompt includes detected keywords, sample messages, and personalization placeholders`() {
        val service = GeminiTemplateSuggestionService()
        val prompt = service.buildPrompt(
            request = TemplateSuggestionRequest(
                keywords = listOf("التوصيل", "السعر"),
                sampleIncomingMessages = listOf("كم سعر التوصيل؟"),
                existingTemplateTitles = listOf("ترحيب عام"),
                tone = SuggestedTemplateTone.CONCISE_DIRECT,
                businessContext = "متجر عطور"
            ),
            keywords = listOf("التوصيل", "السعر")
        )

        assertTrue(prompt.contains("التوصيل"))
        assertTrue(prompt.contains("السعر"))
        assertTrue(prompt.contains("كم سعر التوصيل؟"))
        assertTrue(prompt.contains("{{sender_name}}"))
        assertTrue(prompt.contains("متجر عطور"))
    }
}
