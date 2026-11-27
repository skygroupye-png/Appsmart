package com.example.data.ai

import com.example.data.local.entity.ReplyLogEntity
import com.example.data.local.entity.ReplyRuleEntity
import java.util.Locale

data class DetectedKeywordCluster(
    val keyword: String,
    val occurrenceCount: Int,
    val isExistingRule: Boolean,
    val unansweredCount: Int,
    val sampleMessages: List<String>
)

object IncomingKeywordDetector {

    private val stopWords = setOf(
        // Arabic stop words
        "من", "في", "على", "الى", "إلى", "عن", "مع", "هل", "ما", "ماذا", "كيف", "متى",
        "أين", "اين", "لماذا", "كم", "هذا", "هذه", "ذلك", "تلك", "هنا", "هناك", "انا", "أنا",
        "نحن", "انت", "أنت", "هو", "هي", "هم", "كان", "كانت", "يكون", "تكون", "ان", "أن",
        "إن", "لا", "نعم", "او", "أو", "ثم", "لكن", "بس", "يعني", "لو", "ممكن", "عندي",
        "عندكم", "اريد", "أريد", "ابغى", "أبغى", "ابي", "أبي", "السلام", "عليكم", "مرحبا",
        "اهلا", "أهلاً", "هلا", "شكرا", "شكراً", "يسلمو", "يا", "اخي", "أخي", "اختي", "أختي",
        "اللي", "التي", "الذي", "الذين", "كل", "بعض", "غير", "فقط", "جدا", "جداً", "وش",
        // English stop words
        "the", "and", "for", "you", "your", "are", "with", "that", "this", "have", "from",
        "can", "how", "what", "when", "where", "why", "who", "please", "hello", "hi", "hey",
        "thanks", "thank", "need", "want", "looking", "about", "there", "here"
    )

    private val arabicDiacriticsRegex = Regex("[\\u064B-\\u065F\\u0670]")
    private val splitRegex = Regex("[\\s\\p{Punct}،؛؟«»\"'()\\[\\]{}]+")

    fun extractDetectedKeywords(
        logs: List<ReplyLogEntity>,
        rules: List<ReplyRuleEntity>,
        maxClusters: Int = 12
    ): List<DetectedKeywordCluster> {
        if (logs.isEmpty()) return emptyList()

        val activeRuleKeywords = rules
            .filter { it.keyword.trim() != "*" && it.keyword.isNotBlank() }
            .map { normalizeToken(it.keyword) }
            .toSet()

        val counts = linkedMapOf<String, Int>()
        val unansweredCounts = linkedMapOf<String, Int>()
        val samples = linkedMapOf<String, MutableList<String>>()
        val displayForm = linkedMapOf<String, String>()

        for (log in logs) {
            val messageText = log.incomingMessage.trim()
            if (messageText.isEmpty()) continue

            val isUnanswered = log.deliveryMethod == "NO_MATCH" ||
                log.deliveryMethod == "REPLY_SUPPRESSED" ||
                log.deliveryMethod == "WEBHOOK_NO_REPLY" ||
                log.deliveryMethod.startsWith("SKIPPED_")

            val tokensForLog = linkedSetOf<Pair<String, String>>()

            val matchedKw = log.matchedRuleKeyword.trim()
            if (matchedKw.isNotEmpty() && matchedKw != "*") {
                val norm = normalizeToken(matchedKw)
                if (norm.length >= 2) {
                    tokensForLog += norm to matchedKw
                }
            }

            messageText.split(splitRegex).forEach { rawToken ->
                val cleaned = rawToken.trim()
                val norm = normalizeToken(cleaned)
                if (norm.length >= 3 && norm !in stopWords && !norm.all { it.isDigit() }) {
                    tokensForLog += norm to cleaned
                }
            }

            for ((norm, raw) in tokensForLog) {
                counts[norm] = (counts[norm] ?: 0) + 1
                if (isUnanswered) {
                    unansweredCounts[norm] = (unansweredCounts[norm] ?: 0) + 1
                }
                displayForm.putIfAbsent(norm, raw)
                val list = samples.getOrPut(norm) { mutableListOf() }
                if (list.size < 3 && messageText !in list) {
                    list += messageText
                }
            }
        }

        return counts.entries
            .map { (norm, count) ->
                DetectedKeywordCluster(
                    keyword = displayForm[norm] ?: norm,
                    occurrenceCount = count,
                    isExistingRule = norm in activeRuleKeywords,
                    unansweredCount = unansweredCounts[norm] ?: 0,
                    sampleMessages = samples[norm].orEmpty()
                )
            }
            .sortedWith(
                compareByDescending<DetectedKeywordCluster> { it.unansweredCount > 0 }
                    .thenByDescending { it.occurrenceCount }
                    .thenBy { it.keyword }
            )
            .take(maxClusters)
    }

    internal fun normalizeToken(token: String): String {
        val noDiacritics = arabicDiacriticsRegex.replace(token.trim(), "")
        return noDiacritics
            .replace('أ', 'ا')
            .replace('إ', 'ا')
            .replace('آ', 'ا')
            .replace('ة', 'ه')
            .replace('ى', 'ي')
            .lowercase(Locale.ROOT)
    }
}
